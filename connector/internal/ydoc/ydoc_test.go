package ydoc

import (
	"bytes"
	"testing"
)

func mustDoc(t *testing.T, r *Runtime) *Doc {
	t.Helper()
	d, err := r.NewDoc()
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(d.Free)
	return d
}

func TestEditsTravelBetweenDocuments(t *testing.T) {
	r, err := New()
	if err != nil {
		t.Fatal(err)
	}
	a, b := mustDoc(t, r), mustDoc(t, r)

	u1, err := a.Edit([]Op{{Insert, "# Title\n\nhello 🌍 world"}})
	if err != nil {
		t.Fatal(err)
	}
	if err := b.Apply(u1); err != nil {
		t.Fatal(err)
	}
	// characters outside the BMP: two UTF-16 units in Yjs, which must not shift what follows
	u2, err := b.Edit([]Op{{Keep, "# Title\n\nhello 🌍 "}, {Delete, "world"}, {Insert, "there"}})
	if err != nil {
		t.Fatal(err)
	}
	if err := a.Apply(u2); err != nil {
		t.Fatal(err)
	}
	for _, d := range []*Doc{a, b} {
		if got, _ := d.Text(); got != "# Title\n\nhello 🌍 there" {
			t.Fatalf("text = %q", got)
		}
	}

	// a state loaded into a fresh document gives the same text
	state, err := a.State()
	if err != nil {
		t.Fatal(err)
	}
	c := mustDoc(t, r)
	if err := c.Apply(state); err != nil {
		t.Fatal(err)
	}
	if got, _ := c.Text(); got != "# Title\n\nhello 🌍 there" {
		t.Fatalf("fresh text = %q", got)
	}
}

func TestConcurrentEditsMerge(t *testing.T) {
	r, _ := New()
	a, b := mustDoc(t, r), mustDoc(t, r)
	base, _ := a.Edit([]Op{{Insert, "one\ntwo\n"}})
	_ = b.Apply(base)
	ua, _ := a.Edit([]Op{{Insert, "zero\n"}, {Keep, "one\ntwo\n"}})
	ub, _ := b.Edit([]Op{{Keep, "one\ntwo\n"}, {Insert, "three\n"}})
	_ = a.Apply(ub)
	_ = b.Apply(ua)
	ta, _ := a.Text()
	tb, _ := b.Text()
	if ta != tb || ta != "zero\none\ntwo\nthree\n" {
		t.Fatalf("a = %q, b = %q", ta, tb)
	}
}

func TestEditMustMatchTheText(t *testing.T) {
	r, _ := New()
	a := mustDoc(t, r)
	_, _ = a.Edit([]Op{{Insert, "abc"}})
	if _, err := a.Edit([]Op{{Keep, "abd"}}); err == nil {
		t.Fatal("accepted an edit for another text")
	}
	if _, err := a.Edit([]Op{{Keep, "ab"}}); err == nil {
		t.Fatal("accepted an edit that does not cover the text")
	}
	if u, err := a.Edit([]Op{{Keep, "abc"}}); err != nil || u != nil {
		t.Fatalf("no-op edit: %v, %v", u, err)
	}
}

func TestBrokenUpdatesAreSkipped(t *testing.T) {
	r, _ := New()
	a := mustDoc(t, r)
	u, _ := a.Edit([]Op{{Insert, "abc"}})
	b := mustDoc(t, r)
	if err := b.Apply(u[:len(u)/2]); err == nil {
		t.Fatal("a cut-off update applied without error")
	}
	if err := b.Apply(u); err != nil {
		t.Fatal(err)
	}
	if got, _ := b.Text(); got != "abc" {
		t.Fatalf("text = %q", got)
	}
}

func TestClientIDsDiffer(t *testing.T) {
	r, _ := New()
	a, b := mustDoc(t, r), mustDoc(t, r)
	ua, _ := a.Edit([]Op{{Insert, "x"}})
	ub, _ := b.Edit([]Op{{Insert, "x"}})
	if bytes.Equal(ua, ub) {
		t.Fatal("two documents made the same update: same client id")
	}
}
