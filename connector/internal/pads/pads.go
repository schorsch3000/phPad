// Package pads keeps the connector's copies of pads as Yjs documents and edits them the way a browser tab
// does (frontend/src/sync.js): catch up with ?after=<seq>, make the edit in Yjs, send the update, then save
// a version (checkpoint), because without an open browser nobody else would.
package pads

import (
	"context"
	"errors"
	"fmt"
	"sync"

	"github.com/schorsch3000/phpad/connector/internal/phpad"
	"github.com/schorsch3000/phpad/connector/internal/ydoc"
	"github.com/sergi/go-diff/diffmatchpatch"
)

// ErrUnchanged is returned by an edit function that leaves the text as it is.
var ErrUnchanged = errors.New("nothing to change")

// Store holds one Yjs document per pad the connector has used.
type Store struct {
	rt  *ydoc.Runtime
	api *phpad.Client

	mu   sync.Mutex
	pads map[string]*pad
}

type pad struct {
	mu  sync.Mutex
	doc *ydoc.Doc // nil until loaded, and again after a failed send
	// syncedSeq: the newest sequence number from a load. Like the browser, it only advances from load answers,
	// since sequence numbers are global across pads and not contiguous per pad.
	syncedSeq int64
}

// Result describes a pad after reading or editing it.
type Result struct {
	ID    string
	Title string
	Text  string
	// Changed: the edit changed the text (false when it was already as asked)
	Changed bool
	// Saved: a version was saved after the edit (false only if saving failed; the edit itself is stored)
	Saved bool
	// Skipped: stored updates Yjs refused, left out like the browser does
	Skipped []string
}

func NewStore(rt *ydoc.Runtime, api *phpad.Client) *Store {
	return &Store{rt: rt, api: api, pads: map[string]*pad{}}
}

func (s *Store) get(id string) *pad {
	s.mu.Lock()
	defer s.mu.Unlock()
	p := s.pads[id]
	if p == nil {
		p = &pad{}
		s.pads[id] = p
	}
	return p
}

// catchUp brings the pad's document up to the server's state; the first time, it loads it whole.
func (s *Store) catchUp(ctx context.Context, id string, p *pad) ([]string, error) {
	after := p.syncedSeq
	if p.doc == nil {
		doc, err := s.rt.NewDoc()
		if err != nil {
			return nil, err
		}
		p.doc, p.syncedSeq, after = doc, 0, -1
	}
	l, err := s.api.Load(ctx, id, after)
	if err != nil {
		return nil, err
	}
	var skipped []string
	if l.Checkpoint != nil {
		if err := p.doc.Apply(l.Checkpoint.State); err != nil {
			skipped = append(skipped, fmt.Sprintf("version %d: %v", l.Checkpoint.ID, err))
		}
		p.syncedSeq = max(p.syncedSeq, l.Checkpoint.UptoSeq)
	}
	for _, u := range l.Updates {
		if err := p.doc.Apply(u.Data); err != nil {
			skipped = append(skipped, fmt.Sprintf("update %d: %v", u.Seq, err))
		}
		p.syncedSeq = max(p.syncedSeq, u.Seq)
	}
	return skipped, nil
}

// drop forgets the pad's document: after a failed send it holds an edit the server may not have.
func (p *pad) drop() {
	if p.doc != nil {
		p.doc.Free()
		p.doc = nil
	}
}

// Read returns the pad's current text, including edits not saved as a version yet.
func (s *Store) Read(ctx context.Context, id string) (*Result, error) {
	p := s.get(id)
	p.mu.Lock()
	defer p.mu.Unlock()
	skipped, err := s.catchUp(ctx, id, p)
	if err != nil {
		p.drop()
		return nil, err
	}
	text, err := p.doc.Text()
	if err != nil {
		return nil, err
	}
	return &Result{ID: id, Title: Title(text), Text: text, Skipped: skipped}, nil
}

// Edit changes the pad's text with change, which gets the current text and returns the new one. The
// difference is applied as a minimal Yjs edit, so what others type meanwhile is kept and merged. Then a
// version is saved.
func (s *Store) Edit(ctx context.Context, id string, change func(text string) (string, error)) (*Result, error) {
	p := s.get(id)
	p.mu.Lock()
	defer p.mu.Unlock()
	skipped, err := s.catchUp(ctx, id, p)
	if err != nil {
		p.drop()
		return nil, err
	}
	current, err := p.doc.Text()
	if err != nil {
		return nil, err
	}
	next, err := change(current)
	if errors.Is(err, ErrUnchanged) || (err == nil && next == current) {
		return &Result{ID: id, Title: Title(current), Text: current, Skipped: skipped}, nil
	}
	if err != nil {
		return nil, err
	}
	update, err := p.doc.Edit(Diff(current, next))
	if err != nil {
		p.drop()
		return nil, err
	}
	if update != nil {
		if _, err := s.api.PostUpdate(ctx, id, update); err != nil {
			p.drop()
			return nil, err
		}
	}
	res := &Result{ID: id, Text: next, Changed: true, Skipped: skipped}
	res.Saved = s.checkpoint(ctx, id, p) == nil
	text, _ := p.doc.Text()
	res.Text, res.Title = text, Title(text)
	return res, nil
}

// checkpoint saves a version the way the browser does: load everything up to the newest update first, so
// the version covers what upto_seq says. 409 means someone saved a newer one meanwhile, which is fine.
func (s *Store) checkpoint(ctx context.Context, id string, p *pad) error {
	if _, err := s.catchUp(ctx, id, p); err != nil {
		return err
	}
	state, err := p.doc.State()
	if err != nil {
		return err
	}
	text, err := p.doc.Text()
	if err != nil {
		return err
	}
	if _, err := s.api.PostCheckpoint(ctx, id, p.syncedSeq, state, text); err != nil && !phpad.IsStatus(err, 409) {
		return err
	}
	return nil
}

// Diff turns old into new as edit operations, character by character after a line-level pass, cleaned up
// so the pieces follow words rather than scattered letters.
func Diff(old, new string) []ydoc.Op {
	dmp := diffmatchpatch.New()
	diffs := dmp.DiffMain(old, new, true)
	diffs = dmp.DiffCleanupSemantic(diffs)
	ops := make([]ydoc.Op, 0, len(diffs))
	for _, d := range diffs {
		switch d.Type {
		case diffmatchpatch.DiffEqual:
			ops = append(ops, ydoc.Op{Kind: ydoc.Keep, Text: d.Text})
		case diffmatchpatch.DiffDelete:
			ops = append(ops, ydoc.Op{Kind: ydoc.Delete, Text: d.Text})
		case diffmatchpatch.DiffInsert:
			ops = append(ops, ydoc.Op{Kind: ydoc.Insert, Text: d.Text})
		}
	}
	return ops
}
