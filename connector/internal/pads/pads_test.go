package pads

import (
	"strings"
	"testing"

	"github.com/schorsch3000/phpad/connector/internal/ydoc"
)

func TestDiffRebuildsTheNewText(t *testing.T) {
	cases := [][2]string{
		{"", "# New\n"},
		{"# Old\n", ""},
		{"one two three", "one 2 three"},
		{"a 🌍 b\nc", "a 🌎 b\nc d"},
		{strings.Repeat("line\n", 500), strings.Repeat("line\n", 250) + "inserted\n" + strings.Repeat("line\n", 250)},
	}
	for _, c := range cases {
		var oldText, newText strings.Builder
		for _, op := range Diff(c[0], c[1]) {
			if op.Kind != ydoc.Insert {
				oldText.WriteString(op.Text)
			}
			if op.Kind != ydoc.Delete {
				newText.WriteString(op.Text)
			}
		}
		if oldText.String() != c[0] || newText.String() != c[1] {
			t.Errorf("Diff(%q, %q) does not rebuild both texts", c[0], c[1])
		}
	}
}

func TestDiffKeepsUnchangedParts(t *testing.T) {
	old := "# Notes\n\nfirst paragraph\n\nsecond paragraph\n"
	ops := Diff(old, strings.Replace(old, "second", "2nd", 1))
	kept := 0
	for _, op := range ops {
		if op.Kind == ydoc.Keep {
			kept += len(op.Text)
		}
	}
	if kept < len(old)-len("second") {
		t.Fatalf("only %d of %d characters kept: %v", kept, len(old), ops)
	}
}

func TestTitleFollowsTheServerRule(t *testing.T) {
	cases := map[string]string{
		"# Team meeting\ntext":            "Team meeting",
		"intro\n  #   Spaced  ##\n":       "Spaced",
		"```\n# not a title\n```\n# Real": "Real",
		"~~~~\n# no\n~~~\n# still code\n": "",
		"#no space\n## Second level":      "",
		"text\r\n# Windows\r\n":           "Windows",
		"#\tTab":                          "Tab",
	}
	for text, want := range cases {
		if got := Title(text); got != want {
			t.Errorf("Title(%q) = %q, want %q", text, got, want)
		}
	}
}
