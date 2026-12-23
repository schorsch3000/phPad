package main

import (
	"context"
	"errors"
	"fmt"
	"regexp"
	"strings"
	"time"

	"github.com/modelcontextprotocol/go-sdk/mcp"
	"github.com/schorsch3000/phpad/connector/internal/pads"
	"github.com/schorsch3000/phpad/connector/internal/phpad"
)

type tools struct {
	client *phpad.Client
	store  *pads.Store
}

// pad ids: 22 characters of base64url, alone or in a link (/p/<id>/Title, /p/<id>/present/…)
var (
	padIDOnly = regexp.MustCompile(`^[A-Za-z0-9_-]{22}$`)
	padIDLink = regexp.MustCompile(`/p/([A-Za-z0-9_-]{22})(?:[/?#]|$)`)
)

func padID(s string) (string, error) {
	s = strings.TrimSpace(s)
	if padIDOnly.MatchString(s) {
		return s, nil
	}
	if m := padIDLink.FindStringSubmatch(s); m != nil {
		return m[1], nil
	}
	return "", fmt.Errorf("%q is neither a pad id (22 characters) nor a pad link", s)
}

type listIn struct {
	Tags []string `json:"tags,omitempty" jsonschema:"only pads that have all of these tags"`
}

type searchIn struct {
	Query string   `json:"query" jsonschema:"text to find in titles and text (case-insensitive for ASCII letters)"`
	Tags  []string `json:"tags,omitempty" jsonschema:"only pads that have all of these tags"`
}

type padIn struct {
	Pad string `json:"pad" jsonschema:"the pad's id or link"`
}

type createIn struct {
	Text string   `json:"text" jsonschema:"the pad's Markdown; start it with a '# Title' line"`
	Tags []string `json:"tags,omitempty" jsonschema:"tags for the new pad"`
}

type editIn struct {
	Pad        string `json:"pad" jsonschema:"the pad's id or link"`
	OldText    string `json:"old_text" jsonschema:"the exact text to replace, including whitespace and line breaks; must occur exactly once unless replace_all is set"`
	NewText    string `json:"new_text" jsonschema:"the text to put in its place"`
	ReplaceAll bool   `json:"replace_all,omitempty" jsonschema:"replace every occurrence"`
}

type appendIn struct {
	Pad  string `json:"pad" jsonschema:"the pad's id or link"`
	Text string `json:"text" jsonschema:"Markdown to add at the end, on a new line"`
}

type writeIn struct {
	Pad  string `json:"pad" jsonschema:"the pad's id or link"`
	Text string `json:"text" jsonschema:"the pad's whole new Markdown"`
}

type versionIn struct {
	Pad     string `json:"pad" jsonschema:"the pad's id or link"`
	Version int64  `json:"version" jsonschema:"the version's id, from pad_history"`
}

type tagsIn struct {
	Pad  string   `json:"pad" jsonschema:"the pad's id or link"`
	Tags []string `json:"tags" jsonschema:"the pad's complete list of tags; an empty list removes all"`
}

type noIn struct{}

func (t *tools) register(s *mcp.Server, me *phpad.Me) {
	// me == nil: rights unknown (server not reachable at start), offer everything
	can := func(ok func(*phpad.Me) bool) bool { return me == nil || ok(me) }
	readOnly := &mcp.ToolAnnotations{ReadOnlyHint: true}

	if can(func(m *phpad.Me) bool { return m.CanList }) {
		mcp.AddTool(s, &mcp.Tool{Name: "list_pads", Description: "List all pads, newest change first: id, title, last change and tags.", Annotations: readOnly}, t.list)
	}
	if can(func(m *phpad.Me) bool { return m.CanSearch }) {
		mcp.AddTool(s, &mcp.Tool{Name: "search_pads", Description: "Find pads whose title or text contains a piece of text; up to 100, each with a snippet around the first match. Searches each pad's newest saved version.", Annotations: readOnly}, t.search)
	}
	if can(func(m *phpad.Me) bool { return m.CanRead }) {
		mcp.AddTool(s, &mcp.Tool{Name: "read_pad", Description: "Read a pad's current Markdown, including edits not saved as a version yet.", Annotations: readOnly}, t.read)
		mcp.AddTool(s, &mcp.Tool{Name: "pad_history", Description: "List a pad's saved versions, newest first.", Annotations: readOnly}, t.history)
		mcp.AddTool(s, &mcp.Tool{Name: "read_pad_version", Description: "Read the Markdown of a saved version of a pad.", Annotations: readOnly}, t.readVersion)
	}
	if can(func(m *phpad.Me) bool { return m.CanWrite }) {
		mcp.AddTool(s, &mcp.Tool{Name: "create_pad", Description: "Create a new pad with the given Markdown. Returns its id and link."}, t.create)
		mcp.AddTool(s, &mcp.Tool{Name: "edit_pad", Description: "Replace an exact piece of a pad's text. Read the pad first; old_text must match it exactly, including whitespace. The way to change part of a pad."}, t.edit)
		mcp.AddTool(s, &mcp.Tool{Name: "append_to_pad", Description: "Add Markdown at the end of a pad, on a new line."}, t.appendText)
		mcp.AddTool(s, &mcp.Tool{Name: "write_pad", Description: "Replace a pad's whole text. Only the differences are applied, so others' concurrent typing elsewhere survives; still prefer edit_pad for changes to a part.", Annotations: &mcp.ToolAnnotations{DestructiveHint: ptr(true)}}, t.write)
	}
	if can(func(m *phpad.Me) bool { return m.CanSeeTags }) {
		mcp.AddTool(s, &mcp.Tool{Name: "list_tags", Description: "List all tags with the number of pads that have each.", Annotations: readOnly}, t.listTags)
	}
	if can(func(m *phpad.Me) bool { return m.CanEditTags }) {
		mcp.AddTool(s, &mcp.Tool{Name: "set_pad_tags", Description: "Set a pad's tags (the complete list). Tags are stored lowercase and sorted."}, t.setTags)
	}
}

func ptr[T any](v T) *T { return &v }

func text(s string) *mcp.CallToolResult {
	return &mcp.CallToolResult{Content: []mcp.Content{&mcp.TextContent{Text: s}}}
}

func when(unix int64) string {
	return time.Unix(unix, 0).UTC().Format("2006-01-02 15:04 UTC")
}

func titleOrUntitled(title string) string {
	if title == "" {
		return "(untitled)"
	}
	return title
}

func (t *tools) padList(pads []phpad.PadInfo, empty string) string {
	if len(pads) == 0 {
		return empty
	}
	var b strings.Builder
	for _, p := range pads {
		fmt.Fprintf(&b, "- %s · id %s · changed %s", titleOrUntitled(p.Title), p.ID, when(p.UpdatedAt))
		if len(p.Tags) > 0 {
			fmt.Fprintf(&b, " · tags: %s", strings.Join(p.Tags, ", "))
		}
		if p.Snippet != "" {
			fmt.Fprintf(&b, "\n  %s", p.Snippet)
		}
		b.WriteString("\n")
	}
	return b.String()
}

func (t *tools) list(ctx context.Context, _ *mcp.CallToolRequest, in listIn) (*mcp.CallToolResult, any, error) {
	list, err := t.client.Pads(ctx, "", in.Tags)
	if err != nil {
		return nil, nil, err
	}
	return text(fmt.Sprintf("%d pads:\n%s", len(list), t.padList(list, "(none)"))), nil, nil
}

func (t *tools) search(ctx context.Context, _ *mcp.CallToolRequest, in searchIn) (*mcp.CallToolResult, any, error) {
	if strings.TrimSpace(in.Query) == "" {
		return nil, nil, errors.New("query is empty; use list_pads for all pads")
	}
	list, err := t.client.Pads(ctx, in.Query, in.Tags)
	if err != nil {
		return nil, nil, err
	}
	return text(t.padList(list, "Nothing found. (Search sees each pad's newest saved version.)")), nil, nil
}

// header describes a pad above its text.
func (t *tools) header(ctx context.Context, res *pads.Result) string {
	var b strings.Builder
	fmt.Fprintf(&b, "Pad: %s\nid: %s\nlink: %s\n", titleOrUntitled(res.Title), res.ID, t.client.PadURL(res.ID))
	if me, err := t.client.Me(ctx); err == nil && me.CanSeeTags {
		if tags, err := t.client.Tags(ctx, res.ID); err == nil && len(tags) > 0 {
			fmt.Fprintf(&b, "tags: %s\n", strings.Join(tags, ", "))
		}
	}
	for _, s := range res.Skipped {
		fmt.Fprintf(&b, "warning: skipped stored data Yjs refused (%s)\n", s)
	}
	return b.String()
}

func (t *tools) read(ctx context.Context, _ *mcp.CallToolRequest, in padIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	res, err := t.store.Read(ctx, id)
	if err != nil {
		return nil, nil, err
	}
	return text(t.header(ctx, res) + "--- text ---\n" + res.Text), nil, nil
}

// edited reports the outcome of an edit.
func (t *tools) edited(ctx context.Context, res *pads.Result, what string) *mcp.CallToolResult {
	msg := what
	if !res.Changed {
		msg = "Nothing changed: the text was already like that."
	} else if !res.Saved {
		msg += " Saving a version failed; the edit itself is stored, and the next edit or a browser saves it."
	}
	return text(msg + "\n" + t.header(ctx, res))
}

func (t *tools) create(ctx context.Context, _ *mcp.CallToolRequest, in createIn) (*mcp.CallToolResult, any, error) {
	id, err := t.client.CreatePad(ctx, in.Tags)
	if err != nil {
		return nil, nil, err
	}
	res, err := t.store.Edit(ctx, id, func(string) (string, error) { return in.Text, nil })
	if err != nil {
		return nil, nil, fmt.Errorf("created pad %s, but writing its text failed: %w", id, err)
	}
	return text("Created.\n" + t.header(ctx, res)), nil, nil
}

func (t *tools) edit(ctx context.Context, _ *mcp.CallToolRequest, in editIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	if in.OldText == "" {
		return nil, nil, errors.New("old_text is empty; use append_to_pad to add text, write_pad to fill an empty pad")
	}
	count := 0
	res, err := t.store.Edit(ctx, id, func(current string) (string, error) {
		count = strings.Count(current, in.OldText)
		switch {
		case count == 0:
			return "", errors.New("old_text does not occur in the pad; read it again, it may have changed")
		case count > 1 && !in.ReplaceAll:
			return "", fmt.Errorf("old_text occurs %d times; include more context to make it unique, or set replace_all", count)
		}
		return strings.ReplaceAll(current, in.OldText, in.NewText), nil
	})
	if err != nil {
		return nil, nil, err
	}
	what := "Replaced."
	if count > 1 {
		what = fmt.Sprintf("Replaced %d occurrences.", count)
	}
	return t.edited(ctx, res, what), nil, nil
}

func (t *tools) appendText(ctx context.Context, _ *mcp.CallToolRequest, in appendIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	if in.Text == "" {
		return nil, nil, errors.New("text is empty")
	}
	res, err := t.store.Edit(ctx, id, func(current string) (string, error) {
		if current != "" && !strings.HasSuffix(current, "\n") {
			current += "\n"
		}
		add := in.Text
		if !strings.HasSuffix(add, "\n") {
			add += "\n"
		}
		return current + add, nil
	})
	if err != nil {
		return nil, nil, err
	}
	return t.edited(ctx, res, "Appended."), nil, nil
}

func (t *tools) write(ctx context.Context, _ *mcp.CallToolRequest, in writeIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	res, err := t.store.Edit(ctx, id, func(string) (string, error) { return in.Text, nil })
	if err != nil {
		return nil, nil, err
	}
	return t.edited(ctx, res, "Written."), nil, nil
}

func (t *tools) history(ctx context.Context, _ *mcp.CallToolRequest, in padIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	list, err := t.client.Versions(ctx, id)
	if err != nil {
		return nil, nil, err
	}
	if len(list) == 0 {
		return text("No saved versions yet."), nil, nil
	}
	var b strings.Builder
	for _, v := range list {
		fmt.Fprintf(&b, "- version %d · %s · %s", v.ID, when(v.CreatedAt), titleOrUntitled(v.Title))
		if v.Kind == "restore" {
			b.WriteString(" · restored an older version")
		}
		b.WriteString("\n")
	}
	return text(b.String()), nil, nil
}

func (t *tools) readVersion(ctx context.Context, _ *mcp.CallToolRequest, in versionIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	s, err := t.client.VersionText(ctx, id, in.Version)
	if err != nil {
		return nil, nil, err
	}
	return text(fmt.Sprintf("Version %d of pad %s\n--- text ---\n%s", in.Version, id, s)), nil, nil
}

func (t *tools) listTags(ctx context.Context, _ *mcp.CallToolRequest, _ noIn) (*mcp.CallToolResult, any, error) {
	list, err := t.client.TagCounts(ctx)
	if err != nil {
		return nil, nil, err
	}
	if len(list) == 0 {
		return text("No tags yet."), nil, nil
	}
	var b strings.Builder
	for _, tc := range list {
		fmt.Fprintf(&b, "- %s (%d)\n", tc.Tag, tc.Count)
	}
	return text(b.String()), nil, nil
}

func (t *tools) setTags(ctx context.Context, _ *mcp.CallToolRequest, in tagsIn) (*mcp.CallToolResult, any, error) {
	id, err := padID(in.Pad)
	if err != nil {
		return nil, nil, err
	}
	tags, err := t.client.SetTags(ctx, id, in.Tags)
	if err != nil {
		return nil, nil, err
	}
	if len(tags) == 0 {
		return text("Tags removed."), nil, nil
	}
	return text("Tags: " + strings.Join(tags, ", ")), nil, nil
}
