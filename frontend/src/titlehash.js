// The pad's title in the URL path (/p/<id>/Team-meeting), kept up to date while people type, so a
// copied link says what it points to. The server and the router ignore that part; the id alone
// identifies the pad. The hash stays free for jumps to a section (/p/<id>/Team-meeting#h-goals).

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

/** /p/<id>/<title> for links to a pad. */
export function padPath(id, title) {
    const slug = titleSlug(title || '');
    return `/p/${id}${slug ? `/${encodeURIComponent(slug)}` : ''}`;
}

// a pad (/p/<id>) or a presentation (/p/<id>/present/<id>), each with an optional title part
const ID = '[A-Za-z0-9_-]{22}';
const ROUTE = new RegExp(`^(/p/${ID}(?:/present/${ID})?)(?:/[^/]*)?$`);

/** The path without its title part: what identifies the view (the router compares these). */
export function routePath(path) {
    return path.match(ROUTE)?.[1] ?? path;
}

/** Hashes that jump to a place in the pad (heading anchors, footnotes); any other hash is an old title. */
const SECTION = /^(h-|fn\d|fnref\d)/;

/** Puts the title into the path, keeping a section hash. No reload, no history entry. */
export function showTitleInUrl(title) {
    const base = routePath(location.pathname);
    if (base === location.pathname && !ROUTE.test(base)) return; // not a pad or presentation
    const slug = titleSlug(title);
    const path = base + (slug ? `/${encodeURIComponent(slug)}` : '');
    // links from before the title moved into the path had it in the hash: drop that
    let section;
    try {
        section = SECTION.test(decodeURIComponent(location.hash.slice(1)));
    } catch {
        section = false; // a malformed hash (#%E0) is no section either
    }
    const hash = section ? location.hash : '';
    if (path === location.pathname && hash === location.hash) return;
    history.replaceState(history.state, '', path + location.search + hash);
}
