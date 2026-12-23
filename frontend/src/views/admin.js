// The list of all pads, for whom 'pad_list' in the config allows it, with a search for whom 'pad_search' allows; admins
// can also delete pads from it. The server checks all three on every call.

import { api } from '../api.js';
import { formatTime, h, icon, modal, toast } from '../dom.js';
import { forgetPad } from '../local.js';
import { navigate } from '../router.js';
import { tagChip, tagsPath } from '../tags.js';
import { padPath } from '../titlehash.js';

export async function deletePad(id, title) {
    if (!confirm(`Delete "${title || 'Untitled'}" with its history and images? This cannot be undone.`)) return false;
    try {
        await api(`/api/pads/${id}`, { method: 'DELETE' });
        forgetPad(id);
        return true;
    } catch (err) {
        toast(err.message);
        return false;
    }
}

/**
 * The table of pads (from /api/pads/all): title with the search snippet, tags (if the list has them), last
 * change, and with canDelete a delete button.
 *
 * @param {{id: string, title: string, updated_at: number, snippet?: string, tags?: string[]}[]} pads
 * @param {{query?: string, canDelete: boolean, onDeleted: () => void, onTag?: (tag: string) => void}} options
 *   onTag: a tag chip was clicked (default: go to its list)
 */
export function padTable(pads, { query = '', canDelete, onDeleted, onTag }) {
    const withTags = pads.some((pad) => pad.tags);
    return h(
        'table',
        { class: 'admin-table' },
        h(
            'thead',
            {},
            h(
                'tr',
                {},
                h('th', {}, 'Title'),
                withTags && h('th', {}, 'Tags'),
                h('th', {}, 'Last change'),
                canDelete && h('th', {}, h('span', { class: 'sr-only' }, 'Actions')),
            ),
        ),
        h(
            'tbody',
            {},
            pads.map((pad) =>
                h(
                    'tr',
                    {},
                    h(
                        'td',
                        {},
                        h('a', { href: padPath(pad.id, pad.title) }, pad.title || 'Untitled'),
                        pad.snippet && h('div', { class: 'search-snippet' }, highlight(pad.snippet, query)),
                    ),
                    withTags &&
                        h(
                            'td',
                            {},
                            h(
                                'span',
                                { class: 'tag-list' },
                                (pad.tags ?? []).map((tag) =>
                                    tagChip(tag, { href: tagsPath([tag]), onClick: onTag && (() => onTag(tag)) }),
                                ),
                            ),
                        ),
                    h('td', { class: 'muted' }, formatTime(pad.updated_at)),
                    canDelete &&
                        h(
                            'td',
                            {},
                            h(
                                'button',
                                {
                                    class: 'icon-btn ghost danger',
                                    'aria-label': `Delete ${pad.title || 'Untitled'}`,
                                    title: 'Delete',
                                    onclick: async () => {
                                        if (await deletePad(pad.id, pad.title)) onDeleted();
                                    },
                                },
                                icon('trash'),
                            ),
                        ),
                ),
            ),
        ),
    );
}

/** @param {{canDelete: boolean, canSearch: boolean}} options */
export function padListDialog({ canDelete, canSearch }) {
    const count = h('span', { class: 'muted' });
    const content = h('div', {});
    const refresh = h('button', { class: 'btn small', onclick: load }, 'Refresh');
    const search = h('input', {
        type: 'search',
        class: 'input small',
        placeholder: 'Search titles and text',
        'aria-label': 'Search pads',
    });
    let searchTimer = 0;
    search.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(load, 250);
    });
    let loading = 0;

    async function load() {
        const query = search.value.trim();
        const mine = ++loading; // an older, slower answer must not replace a newer one
        refresh.disabled = true;
        try {
            const pads = await api(`/api/pads/all${query ? `?q=${encodeURIComponent(query)}` : ''}`);
            if (mine === loading) render(pads, query);
        } catch (err) {
            toast(err.message);
        } finally {
            refresh.disabled = false;
        }
    }

    function render(pads, query) {
        count.textContent = listSummary(pads, query);
        if (pads.length === 0)
            return content.replaceChildren(h('p', { class: 'muted' }, query ? 'Nothing found.' : 'No pads yet.'));
        content.replaceChildren(
            padTable(pads, {
                query,
                canDelete,
                onDeleted: load,
                // the list of a tag is a page of its own
                onTag: (tag) => {
                    dialog.close();
                    navigate(tagsPath([tag]));
                },
            }),
        );
    }

    const dialog = modal(
        'All pads',
        h(
            'div',
            { class: 'modal-body scroll' },
            h('div', { class: 'toolbar' }, canSearch && search, count, refresh),
            content,
        ),
    );
    load();
}

/** "12 pads · …" or "3 matches · …" above a list. */
export function listSummary(pads, query) {
    return query
        ? `${pads.length === 100 ? 'First 100' : pads.length} match${pads.length === 1 ? '' : 'es'} · searches each pad's last saved version`
        : `${pads.length} pad${pads.length === 1 ? '' : 's'} · titles update when a version is saved`;
}

/** The snippet with each occurrence of the search text marked (as text nodes: nothing is parsed as HTML). */
function highlight(snippet, query) {
    const parts = [];
    const lower = snippet.toLocaleLowerCase();
    const needle = query.toLocaleLowerCase();
    let pos = 0;
    for (let i = lower.indexOf(needle); needle && i !== -1; i = lower.indexOf(needle, pos)) {
        parts.push(snippet.slice(pos, i), h('mark', {}, snippet.slice(i, i + needle.length)));
        pos = i + needle.length;
    }
    parts.push(snippet.slice(pos));
    return parts;
}
