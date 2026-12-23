package main

import "testing"

func TestPadIDFromIDOrLink(t *testing.T) {
	const id = "AbCdEfGhIjKlMnOpQrSt_-"
	for _, in := range []string{
		id,
		" " + id + "\n",
		"https://pad.example.com/p/" + id,
		"https://pad.example.com/p/" + id + "/Team-meeting",
		"https://pad.example.com/p/" + id + "/present/" + "ZZZZZZZZZZZZZZZZZZZZZZ",
		"https://pad.example.com/p/" + id + "#h-intro",
	} {
		if got, err := padID(in); err != nil || got != id {
			t.Errorf("padID(%q) = %q, %v", in, got, err)
		}
	}
	for _, in := range []string{"", "short", "https://pad.example.com/", "https://pad.example.com/p/" + id + "x"} {
		if _, err := padID(in); err == nil {
			t.Errorf("padID(%q) accepted", in)
		}
	}
}
