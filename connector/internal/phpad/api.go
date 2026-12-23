package phpad

import (
	"context"
	"encoding/base64"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
)

// PadInfo is a pad in the list of all pads.
type PadInfo struct {
	ID        string   `json:"id"`
	Title     string   `json:"title"`
	CreatedAt int64    `json:"created_at"`
	UpdatedAt int64    `json:"updated_at"`
	Snippet   string   `json:"snippet,omitempty"`
	Tags      []string `json:"tags,omitempty"`
}

// Update is one stored Yjs update.
type Update struct {
	Seq  int64
	Data []byte
}

// Checkpoint is a saved version as the load answer has it.
type Checkpoint struct {
	ID      int64
	UptoSeq int64
	State   []byte
}

// Loaded is the answer to loading a pad: the newest checkpoint (if needed) and the updates after it.
type Loaded struct {
	Title      string
	Checkpoint *Checkpoint
	Updates    []Update
}

// Version is an entry of a pad's history.
type Version struct {
	ID        int64  `json:"id"`
	Kind      string `json:"kind"`
	CreatedAt int64  `json:"created_at"`
	Title     string `json:"title"`
}

// TagCount is a tag with the number of pads that have it.
type TagCount struct {
	Tag   string `json:"tag"`
	Count int    `json:"count"`
}

// Pads lists all pads (query empty) or searches their titles and newest saved versions; with tags, only
// pads that have all of them.
func (c *Client) Pads(ctx context.Context, query string, tags []string) ([]PadInfo, error) {
	params := url.Values{}
	if query != "" {
		params.Set("q", query)
	}
	for _, t := range tags {
		params.Add("tag", t)
	}
	path := "/api/pads/all"
	if len(params) > 0 {
		path += "?" + params.Encode()
	}
	var pads []PadInfo
	return pads, c.call(ctx, http.MethodGet, path, nil, &pads)
}

// Load loads a pad: everything with after < 0, else what came after that sequence number.
func (c *Client) Load(ctx context.Context, id string, after int64) (*Loaded, error) {
	path := "/api/pads/" + id
	if after >= 0 {
		path += "?after=" + strconv.FormatInt(after, 10)
	}
	var raw struct {
		Title      string `json:"title"`
		Checkpoint *struct {
			ID      int64  `json:"id"`
			UptoSeq int64  `json:"upto_seq"`
			State   string `json:"state"`
		} `json:"checkpoint"`
		Updates []struct {
			Seq  int64  `json:"seq"`
			Data string `json:"data"`
		} `json:"updates"`
	}
	if err := c.call(ctx, http.MethodGet, path, nil, &raw); err != nil {
		return nil, err
	}
	l := &Loaded{Title: raw.Title}
	if raw.Checkpoint != nil {
		state, err := base64.StdEncoding.DecodeString(raw.Checkpoint.State)
		if err != nil {
			return nil, fmt.Errorf("checkpoint state: %w", err)
		}
		l.Checkpoint = &Checkpoint{ID: raw.Checkpoint.ID, UptoSeq: raw.Checkpoint.UptoSeq, State: state}
	}
	for _, u := range raw.Updates {
		data, err := base64.StdEncoding.DecodeString(u.Data)
		if err != nil {
			return nil, fmt.Errorf("update %d: %w", u.Seq, err)
		}
		l.Updates = append(l.Updates, Update{Seq: u.Seq, Data: data})
	}
	return l, nil
}

// CreatePad makes an empty pad, with tags if given (needs the right to set tags).
func (c *Client) CreatePad(ctx context.Context, tags []string) (string, error) {
	var body any
	if len(tags) > 0 {
		body = map[string]any{"tags": tags}
	}
	var res struct {
		ID string `json:"id"`
	}
	return res.ID, c.call(ctx, http.MethodPost, "/api/pads", body, &res)
}

// PostUpdate stores one Yjs update and returns its sequence number.
func (c *Client) PostUpdate(ctx context.Context, id string, update []byte) (int64, error) {
	body := map[string]any{"steps": []map[string]any{{"t": 0, "u": base64.StdEncoding.EncodeToString(update)}}}
	var res struct {
		Seq int64 `json:"seq"`
	}
	return res.Seq, c.call(ctx, http.MethodPost, "/api/pads/"+id+"/updates", body, &res)
}

// PostCheckpoint saves a version: the whole Yjs state and its text, covering the updates up to uptoSeq.
func (c *Client) PostCheckpoint(ctx context.Context, id string, uptoSeq int64, state []byte, text string) (int64, error) {
	body := map[string]any{
		"upto_seq": uptoSeq,
		"state":    base64.StdEncoding.EncodeToString(state),
		"text":     text,
		"kind":     "auto",
	}
	var res struct {
		ID int64 `json:"id"`
	}
	return res.ID, c.call(ctx, http.MethodPost, "/api/pads/"+id+"/checkpoints", body, &res)
}

// Versions is a pad's history, newest first.
func (c *Client) Versions(ctx context.Context, id string) ([]Version, error) {
	var list []Version
	return list, c.call(ctx, http.MethodGet, "/api/pads/"+id+"/checkpoints", nil, &list)
}

// VersionText is the text of a saved version.
func (c *Client) VersionText(ctx context.Context, id string, version int64) (string, error) {
	var res struct {
		Text string `json:"text"`
	}
	return res.Text, c.call(ctx, http.MethodGet, "/api/pads/"+id+"/checkpoints/"+strconv.FormatInt(version, 10), nil, &res)
}

// Tags are a pad's tags.
func (c *Client) Tags(ctx context.Context, id string) ([]string, error) {
	var res struct {
		Tags []string `json:"tags"`
	}
	return res.Tags, c.call(ctx, http.MethodGet, "/api/pads/"+id+"/tags", nil, &res)
}

// SetTags replaces a pad's tags and returns them as stored (normalized, sorted).
func (c *Client) SetTags(ctx context.Context, id string, tags []string) ([]string, error) {
	if tags == nil {
		tags = []string{}
	}
	var res struct {
		Tags []string `json:"tags"`
	}
	return res.Tags, c.call(ctx, http.MethodPut, "/api/pads/"+id+"/tags", map[string]any{"tags": tags}, &res)
}

// TagCounts lists all tags with how many pads have them.
func (c *Client) TagCounts(ctx context.Context) ([]TagCount, error) {
	var list []TagCount
	return list, c.call(ctx, http.MethodGet, "/api/tags", nil, &list)
}
