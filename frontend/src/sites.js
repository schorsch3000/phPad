// The user's own list of phPad sites to switch between ("Other sites" on the start page, edited at /sites).
// It lives only in this browser and never goes to a server: switching carries it to the other site in the
// fragment of the link (#sites=…, which browsers never send), and that site's page merges it into its own
// copy and takes it out of the address bar at once. So the lists of all sites the user switches between
// keep each other up to date, removals included.
//
// - An entry is {origin, label, at, removed}; `at` is when it was added, renamed or removed, and the newer
//   one wins a merge. A removed site stays as such, so an older list cannot bring it back.
// - The fragment is compressed and base64url-encoded: not readable at a glance, but not encrypted either.
// - A list carries a random key. Only a list with this browser's key here is merged silently; any other
//   (the first switch to a site, or a link someone else made) must be confirmed, so a link cannot slip
//   sites into the list unnoticed.

const STORAGE = 'phpad.sites';
const PARAM = 'sites=';
const MAX_ENTRIES = 200;

/** @typedef {{origin: string, label: string, at: number, removed: boolean}} Site */
/** @typedef {{key: string, sites: Site[]}} SiteList */

/**
 * The origin a typed address stands for ("pad.example.org", "https://pad.example.org/p/…"), or null.
 * Without a scheme it is https.
 */
export function parseOrigin(input) {
    const text = String(input).trim();
    if (!text) return null;
    try {
        const url = new URL(/^[a-z][a-z0-9+.-]*:\/\//i.test(text) ? text : `https://${text}`);
        if (url.protocol !== 'https:' && url.protocol !== 'http:') return null;
        if (url.username || url.password) return null;
        return url.origin;
    } catch {
        return null;
    }
}

function clean(list) {
    const key = typeof list?.key === 'string' && /^[A-Za-z0-9_-]{8,64}$/.test(list.key) ? list.key : '';
    const byOrigin = new Map();
    for (const s of Array.isArray(list?.sites) ? list.sites : []) {
        const origin = typeof s?.origin === 'string' ? parseOrigin(s.origin) : null;
        if (!origin || origin !== s.origin || typeof s.at !== 'number' || !Number.isFinite(s.at)) continue;
        const site = {
            origin,
            label: typeof s.label === 'string' ? s.label.trim().slice(0, 60) : '',
            at: s.at,
            removed: s.removed === true,
        };
        const known = byOrigin.get(origin);
        if (!known || site.at > known.at) byOrigin.set(origin, site);
    }
    // the oldest removed sites go first when the list is full
    const sites = [...byOrigin.values()].sort((a, b) => a.removed - b.removed || b.at - a.at).slice(0, MAX_ENTRIES);
    return { key, sites };
}

/**
 * Both lists in one: per site the newer entry. Of two keys the larger is kept, so two lists that were
 * started apart end up with the same one wherever they meet.
 * @returns {SiteList}
 */
export function mergeLists(a, b) {
    const one = clean(a);
    const two = clean(b);
    return clean({ key: one.key > two.key ? one.key : two.key, sites: [...one.sites, ...two.sites] });
}

/** Whether merging `incoming` into `list` would change which sites it shows, or their labels. */
export function changes(list, incoming) {
    const before = clean(list).sites;
    const after = mergeLists(list, incoming).sites;
    const shown = (sites) =>
        JSON.stringify(
            sites
                .filter((s) => !s.removed)
                .map((s) => [s.origin, s.label])
                .sort(),
        );
    return shown(before) !== shown(after);
}

function bytesToBase64url(bytes) {
    let binary = '';
    for (const b of bytes) binary += String.fromCharCode(b);
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function base64urlToBytes(text) {
    const binary = atob(text.replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(binary, (c) => c.charCodeAt(0));
}

async function pipe(bytes, stream) {
    return new Uint8Array(await new Response(new Blob([bytes]).stream().pipeThrough(stream)).arrayBuffer());
}

/** The list as the text of the fragment (without "sites="). */
export async function encodeList(list) {
    const { key, sites } = clean(list);
    const json = JSON.stringify([1, key, sites.map((s) => [s.origin, s.label, s.at, s.removed ? 1 : 0])]);
    return bytesToBase64url(await pipe(new TextEncoder().encode(json), new CompressionStream('deflate-raw')));
}

/** The list from the text of a fragment, or null if it is not one. */
export async function decodeList(text) {
    try {
        const json = new TextDecoder().decode(
            await pipe(base64urlToBytes(text), new DecompressionStream('deflate-raw')),
        );
        const [version, key, sites] = JSON.parse(json);
        if (version !== 1 || !Array.isArray(sites)) return null;
        return clean({
            key,
            sites: sites.map((s) => Array.isArray(s) && { origin: s[0], label: s[1], at: s[2], removed: s[3] === 1 }),
        });
    } catch {
        return null;
    }
}

/** @returns {SiteList} */
export function loadList() {
    try {
        return clean(JSON.parse(localStorage.getItem(STORAGE) ?? 'null'));
    } catch {
        return clean(null);
    }
}

function saveList(list) {
    try {
        localStorage.setItem(STORAGE, JSON.stringify(clean(list)));
    } catch {
        // storage unavailable: the list is gone with the page
    }
    window.dispatchEvent(new Event('phpad:sites'));
}

function newKey() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return bytesToBase64url(bytes);
}

/** The other sites to switch to, by label (or address). */
export function otherSites() {
    return loadList()
        .sites.filter((s) => !s.removed && s.origin !== location.origin)
        .sort((a, b) => siteName(a).localeCompare(siteName(b)));
}

export function siteName(site) {
    return site.label || site.origin.replace(/^https:\/\//, '');
}

/** Adds a site, or renames one already in the list. This site goes into the list too, so others can switch back. */
export function addSite(origin, label = '') {
    const list = loadList();
    const now = Date.now();
    const self = list.sites.find((s) => s.origin === location.origin);
    const sites = list.sites.filter((s) => s.origin !== origin);
    if (!self || self.removed) sites.push({ origin: location.origin, label: '', at: now, removed: false });
    sites.push({ origin, label, at: now, removed: false });
    saveList({ key: list.key || newKey(), sites });
}

export function removeSite(origin) {
    const list = loadList();
    const sites = list.sites.filter((s) => s.origin !== origin);
    sites.push({ origin, label: '', at: Date.now(), removed: true });
    saveList({ ...list, sites });
}

/** Goes to the other site with the list in the fragment. */
export async function switchTo(origin) {
    location.assign(`${origin}/#${PARAM}${await encodeList(loadList())}`);
}

/**
 * Takes a list that came with the link out of the address bar (at once, before anything else runs) and
 * merges it. `confirm(sites, added)` is asked when it does not carry this browser's key: it gets the other
 * sites the list would then show and the origins among them that are new, and resolves true to take it.
 */
export async function importFromLink(confirm) {
    if (!location.hash.startsWith(`#${PARAM}`)) return;
    const text = location.hash.slice(1 + PARAM.length);
    history.replaceState(history.state, '', location.pathname + location.search);
    const incoming = await decodeList(text);
    if (!incoming) return;
    const list = loadList();
    if (!changes(list, incoming)) {
        if (list.key && list.key === incoming.key) saveList(mergeLists(list, incoming)); // newer removals and dates
        return;
    }
    const merged = mergeLists(list, incoming);
    if (!list.key || list.key !== incoming.key) {
        const known = new Set(list.sites.filter((s) => !s.removed).map((s) => s.origin));
        const sites = merged.sites.filter((s) => !s.removed && s.origin !== location.origin);
        if (!(await confirm(sites, new Set(sites.filter((s) => !known.has(s.origin)).map((s) => s.origin))))) return;
    }
    saveList(merged);
}
