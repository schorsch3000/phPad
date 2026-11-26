// Code color schemes. The CSS for each lives in style.css under [data-code-theme]; the names must
// match Config::CODE_THEMES on the server. The user's own choice wins over the server default.

import { getCodeTheme } from './local.js';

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
