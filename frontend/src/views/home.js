// Start page: a "new pad" button and the pads this browser has opened. There is no public list.

import { api } from '../api.js';
import { formatTime, h, icon, menuButton, toast } from '../dom.js';
import { forgetPad, getRecent } from '../local.js';
import { navigate } from '../router.js';
import { otherSites, siteName, switchTo } from '../sites.js';
import { loadTagCounts, tagChip, tagsPath } from '../tags.js';
import { padPath } from '../titlehash.js';
import { joinDialog } from './join.js';

export function homeView(root, me) {
    const list = h('ul', { class: 'recent' });
    const tagList = h('div', { class: 'tag-list' });
    const tagSection = h('section', { class: 'home-tags', hidden: true }, h('h2', {}, 'Tags'), tagList);
    // pads the server no longer has (deleted by an admin, or from another server); null until asked
    let missing = null;
    const removeMissing = h(
        'button',
        {
            class: 'btn small',
            hidden: true,
            onclick: () => {
                for (const id of missing) forgetPad(id);
                missing = new Set();
                renderList();
            },
        },
        'Remove missing pads',
    );

    function renderList() {
        const recent = getRecent();
        const gone = recent.filter((pad) => missing?.has(pad.id)).length;
        removeMissing.hidden = gone === 0;
        removeMissing.textContent = gone === 1 ? 'Remove 1 missing pad' : `Remove ${gone} missing pads`;
        list.replaceChildren(
            ...recent.map((pad) =>
                h(
                    'li',
                    { class: missing?.has(pad.id) ? 'missing' : undefined },
                    h(
                        'a',
                        {
                            href: padPath(pad.id, pad.title),
                            onclick: (e) => {
                                e.preventDefault();
                                navigate(padPath(pad.id, pad.title));
                            },
                        },
                        h('span', { class: 'recent-title' }, pad.title || 'Untitled'),
                        missing?.has(pad.id) && h('span', { class: 'recent-missing' }, 'no longer exists'),
                        h('span', { class: 'recent-time' }, formatTime(Math.round(pad.at / 1000))),
                    ),
                    h(
                        'button',
                        {
                            class: 'icon-btn ghost',
                            'aria-label': `Remove ${pad.title || 'Untitled'} from this list`,
                            title: 'Remove from this list',
                            onclick: () => {
                                forgetPad(pad.id);
                                renderList();
                            },
                        },
                        icon('close', 14),
                    ),
                ),
            ),
        );
        if (recent.length === 0)
            list.append(
                h('li', { class: 'muted empty' }, 'Pads you open appear here. Only this browser remembers them.'),
            );
    }

    /** Asks the server which pads of the list still exist; offline or not allowed: no marks. */
    async function checkMissing() {
        const ids = getRecent().map((pad) => pad.id);
        if (ids.length === 0) return;
        try {
            const { ids: found } = await api(`/api/pads?ids=${ids.join(',')}`);
            const exists = new Set(found);
            missing = new Set(ids.filter((id) => !exists.has(id)));
            renderList();
        } catch {
            // the list stays unmarked
        }
    }

    /** The tags with their number of pads; each leads to the list of its pads. Hidden while there are none. */
    async function loadTags() {
        try {
            const counts = await loadTagCounts();
            tagList.replaceChildren(...counts.map(({ tag, count }) => tagChip(tag, { count, href: tagsPath([tag]) })));
            tagSection.hidden = counts.length === 0;
        } catch {
            // no tags shown
        }
    }

    // the user's own list of other sites (views/sites.js): a menu to switch, and a button to edit the list
    const siteSlot = h('div', { class: 'row-8' });
    let siteMenu = null;
    function renderSites() {
        siteMenu?.dispose();
        const sites = otherSites();
        siteMenu =
            sites.length > 0
                ? menuButton(
                      'Switch site',
                      sites.map((site) => ({ label: siteName(site), onSelect: () => switchTo(site.origin) })),
                  )
                : null;
        siteSlot.replaceChildren(
            ...[
                siteMenu?.element,
                h(
                    'a',
                    {
                        class: 'icon-btn',
                        href: '/sites',
                        'aria-label': 'Other sites',
                        title: 'Other sites',
                        onclick: (e) => {
                            e.preventDefault();
                            navigate('/sites');
                        },
                    },
                    icon('sites'),
                ),
            ].filter(Boolean),
        );
    }

    async function createPad() {
        try {
            const { id } = await api('/api/pads', { method: 'POST' });
            navigate(`/p/${id}`);
        } catch (err) {
            toast(err.message);
        }
    }

    async function login() {
        await joinDialog(me, { askName: false, forcePassword: true });
        navigate('/', { replace: true });
    }

    async function logout() {
        await api('/api/logout', { method: 'POST' });
        navigate('/', { replace: true });
    }

    root.append(
        h(
            'div',
            { class: 'home' },
            h(
                'header',
                { class: 'home-head' },
                h('span', { class: 'brand' }, h('span', { class: 'brand-ph' }, 'ph'), 'Pad'),
                h(
                    'div',
                    { class: 'row-8' },
                    me.can_list &&
                        h(
                            'a',
                            {
                                class: 'btn',
                                href: '/pads',
                                onclick: (e) => {
                                    e.preventDefault();
                                    navigate('/pads');
                                },
                            },
                            'All pads',
                        ),
                    me.role === 'admin' &&
                        h('button', { class: 'btn', onclick: () => navigate('/admin/style') }, 'Site style'),
                    me.can_read && siteSlot,
                    me.role === 'anon'
                        ? me.access !== 'public' && h('button', { class: 'btn', onclick: login }, 'Log in')
                        : h('button', { class: 'btn', onclick: logout }, 'Log out'),
                ),
            ),
            h(
                'main',
                { class: 'home-main' },
                h(
                    'div',
                    { class: 'row-8' },
                    me.can_write
                        ? h('button', { class: 'btn primary big', onclick: createPad }, 'New pad')
                        : h('button', { class: 'btn primary big', onclick: login }, 'Log in to create pads'),
                    h(
                        'a',
                        {
                            class: 'btn big',
                            href: '/help',
                            onclick: (e) => {
                                e.preventDefault();
                                navigate('/help');
                            },
                        },
                        icon('help', 16),
                        'Markdown guide',
                    ),
                ),
                me.can_see_tags && tagSection,
                h('div', { class: 'recent-head' }, h('h2', {}, 'Recently opened'), me.can_read && removeMissing),
                me.can_read ? list : h('p', { class: 'muted' }, 'This server is private. Log in to open pads.'),
            ),
        ),
    );
    renderList();
    if (me.can_read) {
        checkMissing();
        renderSites();
        window.addEventListener('phpad:sites', renderSites);
    }
    if (me.can_see_tags) loadTags();
    return () => {
        siteMenu?.dispose();
        window.removeEventListener('phpad:sites', renderSites);
    };
}
