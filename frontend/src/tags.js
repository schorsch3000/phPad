// Tags on pads ('tags' in the config): chips, the editor in the pad, and links to the pads with a tag.
// Who sees and sets them is in /api/me (can_see_tags, can_edit_tags); the server checks it on every call.

import { api } from './api.js';
import { h, icon, toast } from './dom.js';
import { navigate } from './router.js';

export const MAX_LENGTH = 40;
export const MAX_PER_PAD = 20;

/** The tag as the server stores it (Tags::normalize() in app/src/Tags.php): spaces collapsed, lowercase. */
export function normalizeTag(tag) {
    return tag.replace(/\s+/g, ' ').trim().normalize('NFC').toLowerCase();
}

/** The list page of the pads that have all these tags: /pads?tag=a&tag=b. */
export function tagsPath(tags) {
    const query = new URLSearchParams(tags.map((tag) => ['tag', tag])).toString();
    return query ? `/pads?${query}` : '/pads';
}

/** The tags of /pads?tag=… in the address bar. */
export function tagsFromLocation() {
    return [...new URLSearchParams(location.search).getAll('tag')].map(normalizeTag).filter(Boolean);
}

/** [{tag, count}] of every tag in use, by name. */
export function loadTagCounts() {
    return api('/api/tags');
}

/**
 * A tag as a chip. With href, a link (navigated in the page); with onRemove, it gets a remove button.
 *
 * @param {string} tag
 * @param {{count?: number, href?: string, onClick?: () => void, onRemove?: () => void, pressed?: boolean}} [options]
 */
export function tagChip(tag, { count, href, onClick, onRemove, pressed } = {}) {
    const label = [
        h('span', { class: 'tag-name' }, tag),
        count !== undefined && h('span', { class: 'tag-count' }, count),
    ];
    let chip;
    if (href)
        chip = h(
            'a',
            {
                class: 'tag',
                href,
                onclick: (e) => {
                    if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
                    e.preventDefault();
                    onClick ? onClick() : navigate(href);
                },
            },
            label,
        );
    else if (onClick)
        chip = h(
            'button',
            { class: 'tag', 'aria-pressed': pressed === undefined ? undefined : String(pressed), onclick: onClick },
            label,
        );
    else chip = h('span', { class: 'tag' }, label);
    if (!onRemove) return chip;
    return h(
        'span',
        { class: 'tag-wrap' },
        chip,
        h(
            'button',
            { class: 'tag-remove', 'aria-label': `Remove tag ${tag}`, title: 'Remove tag', onclick: onRemove },
            icon('close', 12),
        ),
    );
}

/**
 * The tag bar of a pad: its tags as links to their lists, and with canEdit an input that completes existing
 * tags and marks new ones. Returns the element and a refresh() for when someone else changed the tags.
 *
 * @param {string} padId
 * @param {{canEdit: boolean}} options
 */
export function padTagBar(padId, { canEdit }) {
    let tags = [];
    let known = new Map(); // tag => number of pads, for the suggestions
    const chips = h('span', { class: 'tag-list' });
    const listId = `tag-suggestions-${padId}`;
    const datalist = h('datalist', { id: listId });
    const hint = h('span', { class: 'hint', 'aria-live': 'polite' });
    const input =
        canEdit &&
        h('input', {
            class: 'tag-input',
            list: listId,
            maxlength: MAX_LENGTH,
            placeholder: 'Add tag',
            'aria-label': 'Add a tag',
            onfocus: loadKnown,
            oninput: showHint,
            onkeydown: (e) => {
                if (e.key === 'Enter' || e.key === ',') {
                    e.preventDefault();
                    add(input.value);
                } else if (e.key === 'Backspace' && input.value === '' && tags.length > 0) {
                    save(tags.slice(0, -1));
                }
            },
            // picking a suggestion fills the input without a key: add it at once
            onchange: () => known.has(normalizeTag(input.value)) && add(input.value),
        });
    const element = h('div', { class: 'pad-tags', 'aria-label': 'Tags' }, chips, input, datalist, hint);

    function render() {
        chips.replaceChildren(
            ...tags.map((tag) =>
                tagChip(tag, {
                    href: tagsPath([tag]),
                    onRemove: canEdit ? () => save(tags.filter((t) => t !== tag)) : undefined,
                }),
            ),
        );
        if (!canEdit && tags.length === 0) chips.append(h('span', { class: 'muted' }, 'No tags'));
        datalist.replaceChildren(
            ...[...known]
                .filter(([tag]) => !tags.includes(tag))
                .map(([tag, count]) => h('option', { value: tag }, `${count} pad${count === 1 ? '' : 's'}`)),
        );
    }

    function showHint() {
        const tag = normalizeTag(input.value);
        hint.textContent = tag && !known.has(tag) && !tags.includes(tag) ? `Enter creates the new tag "${tag}"` : '';
    }

    async function loadKnown() {
        try {
            known = new Map((await loadTagCounts()).map(({ tag, count }) => [tag, count]));
            render();
        } catch {
            // no suggestions then
        }
    }

    function add(value) {
        const tag = normalizeTag(value);
        input.value = '';
        hint.textContent = '';
        if (!tag || tags.includes(tag)) return;
        if (tags.length >= MAX_PER_PAD) return toast(`A pad has at most ${MAX_PER_PAD} tags`);
        save([...tags, tag]);
    }

    async function save(next) {
        const before = tags;
        tags = next;
        render();
        try {
            ({ tags } = await api(`/api/pads/${padId}/tags`, { method: 'PUT', json: { tags: next } }));
            loadKnown(); // the counts changed, maybe a tag is new
        } catch (err) {
            tags = before;
            render();
            toast(`Could not save the tags: ${err.message}`);
        }
    }

    async function refresh() {
        try {
            ({ tags } = await api(`/api/pads/${padId}/tags`));
            render();
        } catch {
            // the bar keeps what it shows
        }
    }

    refresh();
    return { element, refresh };
}
