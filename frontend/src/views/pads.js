// /pads?tag=a&tag=b: the list of all pads as a page, filtered by tags (all of them) and a search. The tags
// on the start page lead here. Who sees it: 'pad_list'; the search: 'pad_search'; the tags: 'tags' (see tags.js).

import { api } from '../api.js';
import { h, toast } from '../dom.js';
import { navigate } from '../router.js';
import { loadTagCounts, normalizeTag, tagChip, tagsFromLocation, tagsPath } from '../tags.js';
import { listSummary, padTable } from './admin.js';

export function padsView(root, me) {
    let selected = tagsFromLocation();
    let counts = [];
    const heading = h('h1', { class: 'pads-heading' });
    const tagFilter = h('div', { class: 'tag-list tag-filter', role: 'group', 'aria-label': 'Filter by tags' });
    const actions = h('div', { class: 'row-8' });
    const count = h('span', { class: 'muted' });
    const content = h('div', { class: 'pads-list' });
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
        const params = new URLSearchParams(selected.map((tag) => ['tag', tag]));
        if (query) params.set('q', query);
        const mine = ++loading; // an older, slower answer must not replace a newer one
        try {
            const pads = await api(`/api/pads/all${params.size ? `?${params}` : ''}`);
            if (mine !== loading) return;
            count.textContent = listSummary(pads, query);
            content.replaceChildren(
                pads.length === 0
                    ? h('p', { class: 'muted' }, query || selected.length ? 'Nothing found.' : 'No pads yet.')
                    : padTable(pads, {
                          query,
                          canDelete: me.role === 'admin',
                          onDeleted: () => {
                              load();
                              loadTags();
                          },
                          onTag: (tag) => setSelected([tag]),
                      }),
            );
        } catch (err) {
            toast(err.message);
        }
    }

    async function loadTags() {
        if (!me.can_see_tags) return;
        try {
            counts = await loadTagCounts();
        } catch (err) {
            toast(err.message);
        }
        renderTags();
    }

    function renderTags() {
        heading.textContent = selected.length ? `Pads tagged ${selected.join(' + ')}` : 'All pads';
        document.title = heading.textContent;
        const shown = new Set(counts.map(({ tag }) => tag));
        tagFilter.replaceChildren(
            ...counts.map(({ tag, count }) =>
                tagChip(tag, {
                    count,
                    pressed: selected.includes(tag),
                    onClick: () =>
                        setSelected(selected.includes(tag) ? selected.filter((t) => t !== tag) : [...selected, tag]),
                }),
            ),
            // a tag in the address that no pad has (any more)
            ...selected
                .filter((tag) => !shown.has(tag))
                .map((tag) =>
                    tagChip(tag, {
                        count: 0,
                        pressed: true,
                        onClick: () => setSelected(selected.filter((t) => t !== tag)),
                    }),
                ),
        );
        if (me.can_see_tags && counts.length === 0 && selected.length === 0)
            tagFilter.replaceChildren(
                h('span', { class: 'muted' }, 'No tags yet. Add them in a pad, below its title.'),
            );
        // the DOM's replaceChildren() would show a false as the text "false"; h() skips it
        actions.replaceChildren(
            ...[
                me.can_edit_tags &&
                    me.can_write &&
                    selected.length > 0 &&
                    h(
                        'button',
                        { class: 'btn primary small', onclick: createPad },
                        selected.length === 1 ? `New pad tagged ${selected[0]}` : 'New pad with these tags',
                    ),
                selected.length > 0 &&
                    h('button', { class: 'btn small', onclick: () => setSelected([]) }, 'Show all pads'),
                me.role === 'admin' &&
                    selected.length === 1 &&
                    h('button', { class: 'btn small', onclick: () => renameTag(selected[0]) }, 'Rename or merge tag…'),
            ].filter(Boolean),
        );
    }

    function setSelected(tags) {
        selected = tags;
        history.pushState(null, '', tagsPath(tags));
        renderTags();
        load();
    }

    // back and forward between filters: the path stays /pads, so main.js leaves the view to it
    function onPopState() {
        if (location.pathname !== '/pads') return;
        selected = tagsFromLocation();
        renderTags();
        load();
    }
    window.addEventListener('popstate', onPopState);

    async function createPad() {
        try {
            const { id } = await api('/api/pads', { method: 'POST', json: { tags: selected } });
            navigate(`/p/${id}`);
        } catch (err) {
            toast(err.message);
        }
    }

    async function renameTag(from) {
        const answer = prompt(`Rename the tag "${from}" on every pad to (an existing tag merges both):`, from);
        if (answer === null) return;
        const to = normalizeTag(answer);
        if (!to || to === from) return;
        try {
            const { tag, pads } = await api('/api/tags/rename', { method: 'POST', json: { from, to } });
            toast(`Renamed on ${pads} pad${pads === 1 ? '' : 's'}`);
            await loadTags();
            setSelected([tag]);
        } catch (err) {
            toast(err.message);
        }
    }

    root.append(
        h(
            'div',
            { class: 'home' },
            h(
                'header',
                { class: 'home-head' },
                h(
                    'a',
                    {
                        class: 'brand',
                        href: '/',
                        onclick: (e) => {
                            e.preventDefault();
                            navigate('/');
                        },
                    },
                    h('span', { class: 'brand-ph' }, 'ph'),
                    'Pad',
                ),
            ),
            h(
                'main',
                { class: 'home-main wide' },
                heading,
                me.can_see_tags && tagFilter,
                actions,
                h('div', { class: 'toolbar full' }, me.can_search && search, count),
                content,
            ),
        ),
    );
    renderTags();
    loadTags();
    load();
    return () => window.removeEventListener('popstate', onPopState);
}
