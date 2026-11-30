// Where a bare URL ends, as on GitHub: a trailing ~ or _ belongs to the text around it, not to the link.
// linkify-it allows both in URLs, so "~~see https://example.com~~" linked "https://example.com~~" and left
// the strikethrough open, and "_see https://example.com_" lost its link to the emphasis. markdown-it
// already leaves out a trailing * (and . , : ! ?); this does the same for ~ and _. Inside a URL
// (https://example.com/a~b_c) they stay.

const TRAILING = /[~_]+$/;

/** Shortens a linkify-it match by its trailing ~ and _ (in url, text, raw and lastIndex). */
function trim(match) {
    const cut = match.raw.match(TRAILING)?.[0].length ?? 0;
    if (cut === 0 || cut >= match.raw.length) return match;
    match.raw = match.raw.slice(0, -cut);
    match.text = match.text.slice(0, -cut);
    match.url = match.url.slice(0, -cut);
    match.lastIndex -= cut;
    return match;
}

/** markdown-it plugin. Its two linkify rules (inline for URLs with a protocol, core for the rest) ask these two. */
export function linkEnds(md) {
    const { linkify } = md;
    const match = linkify.match.bind(linkify);
    const matchAtStart = linkify.matchAtStart.bind(linkify);
    linkify.match = (text) => match(text)?.map(trim) ?? null;
    linkify.matchAtStart = (text) => {
        const m = matchAtStart(text);
        if (m) return trim(m);
        // right after the host name, linkify-it finds no link at all ("https://example.com_": a host
        // cannot end in _): try once more with the URL's trailing ~ and _ left out
        const word = /^\S+/.exec(text)?.[0] ?? '';
        const shorter = word.replace(TRAILING, '');
        if (shorter === word || shorter === '') return null;
        const retry = matchAtStart(shorter);
        return retry && retry.lastIndex === shorter.length ? retry : null;
    };
}
