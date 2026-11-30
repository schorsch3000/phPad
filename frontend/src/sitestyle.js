// The site's own stylesheet and title, as an admin published them (/admin/style). Every response carries
// X-Phpad-Style, the hash of the style in use; when it changes, the page loads the new stylesheet next to
// the old one and drops the old one once the new one is there: no reload, nobody's typing is disturbed.

let known = null; // hash of the style this page shows ('' for none), null until the first response
let title = 'phPad';
let suspended = false; // the style editor shows the site without it
// ?nocustom: the way back when a style hides what is needed to fix it; stays off until the page is reloaded
const disabled = new URLSearchParams(location.search).has('nocustom');

/** The site's name: "phPad", or the title from the style's front matter. */
export function siteTitle() {
    return title;
}

/** The style in use when the page started (from /api/me). */
export function initSiteStyle(style) {
    known = style.hash;
    title = style.title || 'phPad';
}

/** Called with X-Phpad-Style of every response. */
export function noteStyle(hash) {
    if (hash === null || known === null || hash === known) return;
    known = hash;
    // the title is not in the header (it may be any text): ask for it
    fetch('/api/me', { cache: 'no-store', credentials: 'same-origin' })
        .then((res) => res.json())
        .then((me) => {
            if (me.style?.hash === known) setTitle(me.style.title);
        })
        .catch(() => {});
    if (!suspended) show(hash);
}

function setTitle(newTitle) {
    const old = title;
    title = newTitle || 'phPad';
    // every view's title ends in the site title ("Team meeting · phPad")
    if (document.title.endsWith(old)) document.title = document.title.slice(0, -old.length) + title;
}

/** Shows the style with this hash ('' for none). The old stylesheet stays until the new one has loaded. */
function show(hash) {
    if (disabled) return;
    const old = document.getElementById('custom-style');
    if (!hash) return old?.remove();
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = `/custom/${hash}.css`;
    const done = () => {
        old?.remove();
        link.id = 'custom-style';
    };
    link.addEventListener('load', done, { once: true });
    link.addEventListener('error', done, { once: true });
    document.head.append(link);
}

/**
 * For the style editor: removes the published style from this page. Returns the function that puts it back.
 */
export function suspendSiteStyle() {
    suspended = true;
    document.getElementById('custom-style')?.remove();
    return () => {
        suspended = false;
        if (known) show(known);
    };
}

/** For the style editor: the title it just published, before the next response says so. */
export function publishedSiteStyle(style) {
    known = style.hash;
    setTitle(style.title);
}
