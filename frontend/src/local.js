// Things remembered per browser in localStorage: display name, cursor color, recently opened pads,
// the preferred view. Storage can be unavailable (private mode, blocked), so every access is guarded.

const COLORS = [
    ['#1d4ed8', '#1d4ed833'],
    ['#0f766e', '#0f766e33'],
    ['#c2410c', '#c2410c33'],
    ['#7c3aed', '#7c3aed33'],
    ['#be185d', '#be185d33'],
    ['#15803d', '#15803d33'],
    ['#b45309', '#b4530933'],
    ['#0369a1', '#0369a133'],
];

function read(key, fallback) {
    try {
        const value = localStorage.getItem(key);
        return value === null ? fallback : JSON.parse(value);
    } catch {
        return fallback;
    }
}

function write(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // not persisted; fine for a convenience setting
    }
}

export function getName() {
    return read('phpad.name', '');
}

export function setName(name) {
    write('phpad.name', name);
}

export function getColor() {
    let index = read('phpad.color', null);
    if (typeof index !== 'number' || !COLORS[index]) {
        index = Math.floor(Math.random() * COLORS.length);
        write('phpad.color', index);
    }
    return { color: COLORS[index][0], colorLight: COLORS[index][1] };
}

/** @returns {{id: string, title: string, at: number}[]} newest first */
export function getRecent() {
    const list = read('phpad.recent', []);
    return Array.isArray(list) ? list.filter((p) => p && typeof p.id === 'string') : [];
}

export function rememberPad(id, title) {
    const list = getRecent().filter((p) => p.id !== id);
    list.unshift({ id, title: title || '', at: Date.now() });
    write('phpad.recent', list.slice(0, 100));
}

export function forgetPad(id) {
    write(
        'phpad.recent',
        getRecent().filter((p) => p.id !== id),
    );
}

export function getView() {
    const view = read('phpad.view', 'split');
    return ['editor', 'split', 'preview'].includes(view) ? view : 'split';
}

export function setView(view) {
    write('phpad.view', view);
}

/** Presenter control tokens, per tab: a reload keeps control, another tab does not get it. */
export function getPresenterToken(pid) {
    try {
        return sessionStorage.getItem(`phpad.present.${pid}`);
    } catch {
        return null;
    }
}

export function setPresenterToken(pid, token) {
    try {
        sessionStorage.setItem(`phpad.present.${pid}`, token);
    } catch {
        // without storage the presenter loses control on reload
    }
}

/** The user's code color scheme, or '' for the server default. */
export function getCodeTheme() {
    const theme = read('phpad.codeTheme', '');
    return typeof theme === 'string' ? theme : '';
}

export function setCodeTheme(theme) {
    write('phpad.codeTheme', theme);
}

/** Light or dark: 'light', 'dark', or '' to follow the system. */
export function getColorMode() {
    const mode = read('phpad.colorMode', '');
    return mode === 'light' || mode === 'dark' ? mode : '';
}

export function setColorMode(mode) {
    write('phpad.colorMode', mode);
}

/** The site style an admin is editing and has not published yet, with the hash of the version it started from. */
export function getStyleDraft() {
    const draft = read('phpad.styleDraft', null);
    return draft && typeof draft.text === 'string' && typeof draft.base === 'string' ? draft : null;
}

export function setStyleDraft(draft) {
    if (draft) write('phpad.styleDraft', draft);
    else {
        try {
            localStorage.removeItem('phpad.styleDraft');
        } catch {
            // nothing stored then either
        }
    }
}

/** Whether the style editor applies what is being typed to its own page. */
export function getStylePreview() {
    return read('phpad.stylePreview', true) !== false;
}

export function setStylePreview(on) {
    write('phpad.stylePreview', on);
}
