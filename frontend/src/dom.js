// Minimal DOM building. Text always goes in as text nodes, never as HTML.

/**
 * h('button', {class: 'btn', onclick: fn}, 'Label', child, ...)
 * Attributes starting with "on" become event listeners; true/false toggle boolean attributes.
 */
export function h(tag, attrs = {}, ...children) {
    const el = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) {
        if (value === undefined || value === null || value === false) continue;
        if (key.startsWith('on') && typeof value === 'function') el.addEventListener(key.slice(2), value);
        else if (value === true) el.setAttribute(key, '');
        else el.setAttribute(key, String(value));
    }
    append(el, children);
    return el;
}

function append(el, children) {
    for (const child of children) {
        if (child === null || child === undefined || child === false) continue;
        if (Array.isArray(child)) append(el, child);
        else el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
}

const ICONS = {
    image: '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/>',
    history: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
    present: '<path d="M2 4h20v12H2z"/><path d="M12 16v4"/><path d="M8 20h8"/>',
    prev: '<path d="m15 18-6-6 6-6"/>',
    next: '<path d="m9 18 6-6-6-6"/>',
    close: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    trash: '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/>',
    fullscreen: '<path d="M8 3H3v5"/><path d="M16 3h5v5"/><path d="M8 21H3v-5"/><path d="M16 21h5v-5"/>',
    copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
    check: '<path d="M20 6 9 17l-5-5"/>',
    help: '<circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
    download: '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/>',
    format: '<path d="M4 6h16"/><path d="M4 12h10"/><path d="M4 18h13"/><path d="m18 11 1.5 1.5L18 14"/>',
    sites: '<circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15 15 0 0 1 0 20a15 15 0 0 1 0-20"/>',
    link: '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
};

/** Inline stroke icon; the SVG markup is our own constant, not user input. */
export function icon(name, size = 16) {
    const span = document.createElement('span');
    span.className = 'icon';
    span.setAttribute('aria-hidden', 'true');
    span.innerHTML = `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${ICONS[name]}</svg>`;
    return span;
}

export function formatTime(seconds) {
    return new Date(seconds * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

export function timeAgo(ms) {
    const s = Math.round((Date.now() - ms) / 1000);
    if (s < 60) return 'just now';
    if (s < 3600) return `${Math.round(s / 60)} min ago`;
    if (s < 86400) return `${Math.round(s / 3600)} h ago`;
    return `${Math.round(s / 86400)} days ago`;
}

/** Modal dialog using <dialog>. Returns the element; content is built by the caller. */
export function modal(title, ...content) {
    const dialog = h(
        'dialog',
        { class: 'modal', 'aria-labelledby': 'modal-title' },
        h(
            'div',
            { class: 'modal-head' },
            h('h2', { id: 'modal-title' }, title),
            h(
                'button',
                { class: 'icon-btn ghost', 'aria-label': 'Close', onclick: () => dialog.close() },
                icon('close'),
            ),
        ),
        ...content,
    );
    dialog.addEventListener('close', () => dialog.remove());
    document.body.append(dialog);
    dialog.showModal();
    return dialog;
}

export function toast(message) {
    const el = h('div', { class: 'toast', role: 'status' }, message);
    document.body.append(el);
    setTimeout(() => el.remove(), 4000);
}

/**
 * Button with a drop-down menu. Keyboard: Enter/Space/ArrowDown open it on the first item,
 * ArrowUp/ArrowDown/Home/End move, Escape closes and returns focus to the button, Tab closes.
 *
 * @param {string} label
 * @param {{label: string, onSelect: () => void, danger?: boolean}[]} items
 * @param {{iconName?: string}} [options] iconName: an icon button (label becomes its tooltip and aria-label)
 * @returns {{element: HTMLElement, dispose: () => void}}
 */
export function menuButton(label, items, { iconName } = {}) {
    const buttons = items.map((item) =>
        h(
            'button',
            {
                role: 'menuitem',
                tabindex: '-1',
                class: item.danger ? 'danger' : undefined,
                onclick: () => {
                    close();
                    item.onSelect();
                },
            },
            item.label,
        ),
    );
    const menu = h('div', { class: 'menu', role: 'menu', hidden: true }, buttons);
    const trigger = iconName
        ? h(
              'button',
              {
                  class: 'icon-btn',
                  'aria-label': label,
                  title: label,
                  'aria-haspopup': 'menu',
                  'aria-expanded': 'false',
              },
              icon(iconName),
          )
        : h('button', { class: 'btn small', 'aria-haspopup': 'menu', 'aria-expanded': 'false' }, label);
    const element = h('div', { class: 'menu-wrap' }, trigger, menu);

    function open(focusIndex = 0) {
        menu.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        buttons[focusIndex]?.focus();
    }
    function close(returnFocus = false) {
        if (menu.hidden) return;
        menu.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (returnFocus) trigger.focus();
    }

    trigger.addEventListener('click', () => (menu.hidden ? open() : close()));
    trigger.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            open(0);
        }
        if (e.key === 'ArrowUp') {
            e.preventDefault();
            open(buttons.length - 1);
        }
    });
    menu.addEventListener('keydown', (e) => {
        const i = buttons.indexOf(document.activeElement);
        const move = { ArrowDown: i + 1, ArrowUp: i - 1, Home: 0, End: buttons.length - 1 }[e.key];
        if (move !== undefined) {
            e.preventDefault();
            buttons[(move + buttons.length) % buttons.length].focus();
        } else if (e.key === 'Escape') {
            e.preventDefault();
            close(true);
        } else if (e.key === 'Tab') {
            close();
        }
    });
    const onOutside = (e) => {
        if (!element.contains(e.target)) close();
    };
    document.addEventListener('click', onOutside);

    return { element, dispose: () => document.removeEventListener('click', onOutside) };
}
