// Light or dark mode, and code color schemes. Dark mode follows the system unless the user chose one
// (<html data-theme="light|dark">, style.css). Code schemes live in style.css under [data-code-theme];
// the names must match Config::CODE_THEMES on the server. The user's own choice wins over the server default.

import { h } from './dom.js';
import { getCodeTheme, getColorMode, setCodeTheme, setColorMode } from './local.js';

const systemDark = matchMedia('(prefers-color-scheme: dark)');

/** Whether the page shows dark colors now (drawings that are not CSS, like diagrams, ask this). */
export function isDark() {
    const mode = document.documentElement.dataset.theme;
    return mode ? mode === 'dark' : systemDark.matches;
}

/** Applies the user's light/dark choice; views listen to "themechange" to redraw what CSS cannot recolor. */
export function applyColorMode() {
    const mode = getColorMode();
    if (mode) document.documentElement.dataset.theme = mode;
    else delete document.documentElement.dataset.theme;
    window.dispatchEvent(new Event('themechange'));
}
systemDark.addEventListener('change', () => {
    if (!getColorMode()) window.dispatchEvent(new Event('themechange'));
});

/** "Theme" select in the status bar: follow the system, or always light or dark. */
export function colorModePicker() {
    const select = h(
        'select',
        { id: 'color-mode', class: 'mini-select' },
        h('option', { value: '' }, 'System'),
        h('option', { value: 'light' }, 'Light'),
        h('option', { value: 'dark' }, 'Dark'),
    );
    select.value = getColorMode();
    select.addEventListener('change', () => {
        setColorMode(select.value);
        applyColorMode();
    });
    return h('label', { class: 'mini-field', for: 'color-mode' }, 'Theme', select);
}

export const CODE_THEMES = {
    dracula: 'Dracula',
    github: 'GitHub',
    one: 'One',
    solarized: 'Solarized',
    nord: 'Nord',
    monokai: 'Monokai',
    gruvbox: 'Gruvbox',
};

let serverDefault = 'dracula';

/** Called with /api/me's code_theme; applies the user's choice or that default. */
export function applyCodeTheme(defaultTheme = serverDefault) {
    if (CODE_THEMES[defaultTheme]) serverDefault = defaultTheme;
    const own = getCodeTheme();
    document.documentElement.dataset.codeTheme = CODE_THEMES[own] ? own : serverDefault;
}

export function serverCodeTheme() {
    return serverDefault;
}

/** "Code colors" select in the status bar: the user's own scheme, or the server default. */
export function codeThemePicker() {
    const select = h(
        'select',
        { id: 'code-theme', class: 'mini-select' },
        h('option', { value: '' }, `Server default (${CODE_THEMES[serverCodeTheme()]})`),
        Object.entries(CODE_THEMES).map(([id, label]) => h('option', { value: id }, label)),
    );
    select.value = CODE_THEMES[getCodeTheme()] ? getCodeTheme() : '';
    select.addEventListener('change', () => {
        setCodeTheme(select.value);
        applyCodeTheme();
    });
    return h('label', { class: 'mini-field', for: 'code-theme' }, 'Code colors', select);
}
