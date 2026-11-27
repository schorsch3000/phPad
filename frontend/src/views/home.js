// Start page: a "new pad" button and the pads this browser has opened. There is no public list.

import { api } from '../api.js';
import { formatTime, h, icon, toast } from '../dom.js';
import { forgetPad, getRecent } from '../local.js';
import { navigate } from '../router.js';
import { titleSlug } from '../titlehash.js';
import { adminPadsDialog } from './admin.js';
import { joinDialog } from './join.js';

/** /p/<id>#Title, like the address bar of an open pad */
function padLink(pad) {
    const slug = titleSlug(pad.title || '');
    return `/p/${pad.id}${slug ? `#${encodeURIComponent(slug)}` : ''}`;
}

export function homeView(root, me) {
    const list = h('ul', { class: 'recent' });

    function renderList() {
        const recent = getRecent();
        list.replaceChildren(
            ...recent.map((pad) =>
                h(
                    'li',
                    {},
                    h(
                        'a',
                        {
                            href: padLink(pad),
                            onclick: (e) => {
                                e.preventDefault();
                                navigate(padLink(pad));
                            },
                        },
                        h('span', { class: 'recent-title' }, pad.title || 'Untitled'),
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
                    me.role === 'admin' && h('button', { class: 'btn', onclick: () => adminPadsDialog() }, 'All pads'),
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
                h('h2', {}, 'Recently opened'),
                me.can_read ? list : h('p', { class: 'muted' }, 'This server is private. Log in to open pads.'),
            ),
        ),
    );
    renderList();
    return () => {};
}
