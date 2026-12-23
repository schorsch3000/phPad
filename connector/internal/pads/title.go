package pads

import (
	"regexp"
	"strings"
	"unicode/utf8"
)

var (
	fenceOpen  = regexp.MustCompile("^ {0,3}(`{3,}|~{3,})")
	fenceClose = regexp.MustCompile("^ {0,3}(`{3,}|~{3,})\\s*$")
	heading1   = regexp.MustCompile(`^ {0,3}#[ \t]+(.+?)[ \t#]*$`)
	lineBreak  = regexp.MustCompile(`\r?\n`)
)

// Title is the pad's title by the server's rule (PadStore::titleOf, titleOf() in frontend/src/titlehash.js):
// the first H1 outside fenced code blocks, at most 200 characters; ” without one.
func Title(text string) string {
	fence := ""
	for _, line := range lineBreak.Split(text, -1) {
		if fence != "" {
			if m := fenceClose.FindStringSubmatch(line); m != nil && m[1][0] == fence[0] && len(m[1]) >= len(fence) {
				fence = ""
			}
		} else if m := fenceOpen.FindStringSubmatch(line); m != nil {
			fence = m[1]
		} else if m := heading1.FindStringSubmatch(line); m != nil {
			title := strings.TrimSpace(m[1])
			if utf8.RuneCountInString(title) > 200 {
				title = string([]rune(title)[:200])
			}
			return strings.ToValidUTF8(title, "�")
		}
	}
	return ""
}
