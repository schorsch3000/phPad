// The pad's title in the URL hash (/p/<id>#Team-meeting), kept up to date while people type, so a
// copied link says what it points to. The hash never reaches the server; the id alone identifies the pad.

/** Same rule as the server: the first level-1 heading. */
export function titleOf(text) {
    // the same rule as PadStore::titleOf(): lines inside fenced code blocks do not count
    let fence = null;
    for (const line of text.split(/\r?\n/)) {
        let m;
        if (fence !== null) {
            if ((m = /^ {0,3}(`{3,}|~{3,})\s*$/.exec(line)) && m[1][0] === fence[0] && m[1].length >= fence.length)
                fence = null;
        } else if ((m = /^ {0,3}(`{3,}|~{3,})/.exec(line))) {
            fence = m[1];
        } else if ((m = /^ {0,3}#[ \t]+(.+?)[ \t#]*$/.exec(line))) {
            return m[1].trim().slice(0, 200);
        }
    }
    return '';
}

/** "Team meeting: 2026/11/26" -> "Team-meeting-2026-11-26"; letters of any script are kept. */
export function titleSlug(title) {
    return title
        .replace(/[^\p{L}\p{N}]+/gu, '-')
        .replace(/^-|-$/g, '')
        .slice(0, 80);
}

/** Hashes that jump to a place in the pad (heading anchors, footnotes) are left alone. */
const SECTION = /^(h-|fn\d|fnref\d)/;

/** Puts the title into the hash, unless the hash points to a section. No reload, no history entry. */
export function showTitleInUrl(title) {
    const current = decodeURIComponent(location.hash.slice(1));
    if (SECTION.test(current)) return;
    const slug = titleSlug(title);
    if (slug === current) return;
    history.replaceState(
        history.state,
        '',
        location.pathname + location.search + (slug ? `#${encodeURIComponent(slug)}` : ''),
    );
}
