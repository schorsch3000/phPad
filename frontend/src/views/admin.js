// Admin-only: list all pads and delete them. The server checks the admin role on every call.

import { api } from '../api.js';
import { formatTime, h, icon, modal, toast } from '../dom.js';
import { forgetPad } from '../local.js';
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

export function adminPadsDialog() {
    const count = h('span', { class: 'muted' });
    const content = h('div', {});
    const refresh = h('button', { class: 'btn small', onclick: load }, 'Refresh');

    async function load() {
        refresh.disabled = true;
        try {
            render(await api('/api/admin/pads'));
        } catch (err) {
            toast(err.message);
        } finally {
            refresh.disabled = false;
        }
    }

    function render(pads) {
        count.textContent = `${pads.length} pad${pads.length === 1 ? '' : 's'} · titles update when a version is saved`;
        if (pads.length === 0) return content.replaceChildren(h('p', { class: 'muted' }, 'No pads yet.'));
        content.replaceChildren(
            h(
                'table',
                { class: 'admin-table' },
                h(
                    'thead',
                    {},
                    h(
                        'tr',
                        {},
                        h('th', {}, 'Title'),
                        h('th', {}, 'Last change'),
                        h('th', {}, h('span', { class: 'sr-only' }, 'Actions')),
                    ),
                ),
                h(
                    'tbody',
                    {},
                    pads.map((pad) => {
                        const row = h(
                            'tr',
                            {},
                            h('td', {}, h('a', { href: padPath(pad.id, pad.title) }, pad.title || 'Untitled')),
                            h('td', { class: 'muted' }, formatTime(pad.updated_at)),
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
                                            if (await deletePad(pad.id, pad.title)) load();
                                        },
                                    },
                                    icon('trash'),
                                ),
                            ),
                        );
                        return row;
                    }),
                ),
            ),
        );
    }

    modal(
        'All pads',
        h('div', { class: 'modal-body scroll' }, h('div', { class: 'toolbar' }, count, refresh), content),
    );
    load();
}
