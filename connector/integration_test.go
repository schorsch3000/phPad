package main

// Against a running phPad (dev/up): PHPAD_TEST_URL=http://localhost:8080 PHPAD_TEST_PASSWORD=admin go test ./...
// The site needs pad_list and pad_search for the password's role, and tags 'editors' (or an admin password).

import (
	"context"
	"os"
	"regexp"
	"strconv"
	"strings"
	"testing"

	"github.com/modelcontextprotocol/go-sdk/mcp"
	"github.com/schorsch3000/phpad/connector/internal/pads"
	"github.com/schorsch3000/phpad/connector/internal/phpad"
	"github.com/schorsch3000/phpad/connector/internal/ydoc"
)

type harness struct {
	t       *testing.T
	ctx     context.Context
	session *mcp.ClientSession
	client  *phpad.Client
	rt      *ydoc.Runtime
}

func newHarness(t *testing.T) *harness {
	base := os.Getenv("PHPAD_TEST_URL")
	if base == "" {
		t.Skip("PHPAD_TEST_URL not set")
	}
	ctx := t.Context()
	client, err := phpad.New(base, os.Getenv("PHPAD_TEST_PASSWORD"))
	if err != nil {
		t.Fatal(err)
	}
	rt, err := ydoc.New()
	if err != nil {
		t.Fatal(err)
	}
	me, err := client.Me(ctx)
	if err != nil {
		t.Fatal(err)
	}
	server := mcp.NewServer(&mcp.Implementation{Name: "phpad", Version: "test"}, nil)
	(&tools{client: client, store: pads.NewStore(rt, client)}).register(server, me)
	st, ct := mcp.NewInMemoryTransports()
	if _, err := server.Connect(ctx, st, nil); err != nil {
		t.Fatal(err)
	}
	session, err := mcp.NewClient(&mcp.Implementation{Name: "test"}, nil).Connect(ctx, ct, nil)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = session.Close() })
	return &harness{t: t, ctx: ctx, session: session, client: client, rt: rt}
}

// call runs a tool and returns its text; wantErr says whether it must fail.
func (h *harness) call(name string, args map[string]any, wantErr bool) string {
	h.t.Helper()
	res, err := h.session.CallTool(h.ctx, &mcp.CallToolParams{Name: name, Arguments: args})
	if err != nil {
		h.t.Fatalf("%s: %v", name, err)
	}
	var b strings.Builder
	for _, c := range res.Content {
		if tc, ok := c.(*mcp.TextContent); ok {
			b.WriteString(tc.Text)
		}
	}
	if res.IsError != wantErr {
		h.t.Fatalf("%s: IsError = %v: %s", name, res.IsError, b.String())
	}
	return b.String()
}

var idLine = regexp.MustCompile(`(?m)^id: ([A-Za-z0-9_-]{22})$`)

func (h *harness) create(text string, tags ...string) string {
	h.t.Helper()
	out := h.call("create_pad", map[string]any{"text": text, "tags": tags}, false)
	m := idLine.FindStringSubmatch(out)
	if m == nil {
		h.t.Fatalf("no id in %q", out)
	}
	return m[1]
}

// fresh loads a pad the way a browser opening it does: a new document from the server's data alone.
func (h *harness) fresh(id string) string {
	h.t.Helper()
	l, err := h.client.Load(h.ctx, id, -1)
	if err != nil {
		h.t.Fatal(err)
	}
	doc, err := h.rt.NewDoc()
	if err != nil {
		h.t.Fatal(err)
	}
	defer doc.Free()
	if l.Checkpoint != nil {
		if err := doc.Apply(l.Checkpoint.State); err != nil {
			h.t.Fatal(err)
		}
	}
	for _, u := range l.Updates {
		if err := doc.Apply(u.Data); err != nil {
			h.t.Fatal(err)
		}
	}
	text, _ := doc.Text()
	return text
}

func TestToolsAgainstServer(t *testing.T) {
	h := newHarness(t)
	id := h.create("# Agent notes\n\nThe sky is green.\n", "mcp-test")

	if got := h.fresh(id); got != "# Agent notes\n\nThe sky is green.\n" {
		t.Fatalf("fresh load = %q", got)
	}
	out := h.call("read_pad", map[string]any{"pad": h.client.PadURL(id) + "/Agent-notes"}, false)
	if !strings.Contains(out, "Pad: Agent notes") || !strings.Contains(out, "The sky is green.") || !strings.Contains(out, "tags: mcp-test") {
		t.Fatalf("read_pad = %q", out)
	}

	h.call("edit_pad", map[string]any{"pad": id, "old_text": "green", "new_text": "blue"}, false)
	h.call("edit_pad", map[string]any{"pad": id, "old_text": "purple", "new_text": "x"}, true)
	h.call("append_to_pad", map[string]any{"pad": id, "text": "- one\n- two"}, false)
	h.call("edit_pad", map[string]any{"pad": id, "old_text": "- ", "new_text": "* "}, true) // twice: ambiguous
	h.call("edit_pad", map[string]any{"pad": id, "old_text": "- ", "new_text": "* ", "replace_all": true}, false)
	want := "# Agent notes\n\nThe sky is blue.\n* one\n* two\n"
	if got := h.fresh(id); got != want {
		t.Fatalf("after edits = %q", got)
	}

	// every edit saved a version: search finds the newest text, history lists them
	if out := h.call("search_pads", map[string]any{"query": "sky is blue"}, false); !strings.Contains(out, id) {
		t.Fatalf("search_pads = %q", out)
	}
	if out := h.call("list_pads", map[string]any{"tags": []string{"mcp-test"}}, false); !strings.Contains(out, id) {
		t.Fatalf("list_pads = %q", out)
	}
	hist := h.call("pad_history", map[string]any{"pad": id}, false)
	versions := regexp.MustCompile(`version (\d+)`).FindAllStringSubmatch(hist, -1)
	if len(versions) != 4 { // create, edit, append, replace_all; the refused edits saved nothing
		t.Fatalf("pad_history = %q", hist)
	}
	oldest, _ := strconv.Atoi(versions[len(versions)-1][1])
	if out := h.call("read_pad_version", map[string]any{"pad": id, "version": oldest}, false); !strings.Contains(out, "green") {
		t.Fatalf("read_pad_version = %q", out)
	}

	h.call("write_pad", map[string]any{"pad": id, "text": "# Agent notes\n\nRewritten.\n"}, false)
	if got := h.fresh(id); got != "# Agent notes\n\nRewritten.\n" {
		t.Fatalf("after write_pad = %q", got)
	}
	if out := h.call("set_pad_tags", map[string]any{"pad": id, "tags": []string{"MCP-Test", "second"}}, false); !strings.Contains(out, "mcp-test, second") {
		t.Fatalf("set_pad_tags = %q", out)
	}
	h.call("read_pad", map[string]any{"pad": "not-a-pad"}, true)
}

// Someone else (a browser) edits from an older state at the same time: both edits survive.
func TestConcurrentEditsAreMerged(t *testing.T) {
	h := newHarness(t)
	id := h.create("# Shared\n\nline one\nline two\n")

	other, err := h.rt.NewDoc()
	if err != nil {
		t.Fatal(err)
	}
	defer other.Free()
	l, err := h.client.Load(h.ctx, id, -1)
	if err != nil {
		t.Fatal(err)
	}
	if l.Checkpoint != nil {
		_ = other.Apply(l.Checkpoint.State)
	}
	for _, u := range l.Updates {
		_ = other.Apply(u.Data)
	}

	// the agent edits, then the other side sends an edit it made without having seen the agent's
	h.call("edit_pad", map[string]any{"pad": id, "old_text": "line one", "new_text": "line ONE"}, false)
	before, _ := other.Text()
	update, err := other.Edit(pads.Diff(before, strings.Replace(before, "line two", "line two\nline three", 1)))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := h.client.PostUpdate(h.ctx, id, update); err != nil {
		t.Fatal(err)
	}

	want := "# Shared\n\nline ONE\nline two\nline three\n"
	if out := h.call("read_pad", map[string]any{"pad": id}, false); !strings.HasSuffix(out, "--- text ---\n"+want) {
		t.Fatalf("read_pad = %q", out)
	}
	if got := h.fresh(id); got != want {
		t.Fatalf("fresh load = %q", got)
	}
	// and the agent's next edit builds on the merged text
	h.call("append_to_pad", map[string]any{"pad": id, "text": "line four"}, false)
	if got := h.fresh(id); got != want+"line four\n" {
		t.Fatalf("after append = %q", got)
	}
}
