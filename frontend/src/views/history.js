// History drawer: list of checkpoints, preview of one, restore as a normal edit.

import { api } from '../api.js';
import { formatTime, h, icon, toast } from '../dom.js';
import { renderInto } from '../markdown.js';

/**
 * @param {import('../sync.js').PadSync} sync
 * @param {boolean} canWrite
 */
export function historyDrawer(sync, canWrite) {
    const list = h('ol', { class: 'history-list' });
    const preview = h('div', { class: 'history-preview markdown' });
    const restoreBtn = h('button', { class: 'btn primary', disabled: true }, 'Restore this version');
    let selected = null;

    const drawer = h(
        'aside',
        { class: 'drawer', 'aria-label': 'History' },
        h(
            'div',
            { class: 'drawer-head' },
            h('h2', {}, 'History'),
            h('button', { class: 'icon-btn ghost', 'aria-label': 'Close history', onclick: close }, icon('close')),
        ),
        h('div', { class: 'drawer-body' }, list, preview),
        canWrite && h('div', { class: 'drawer-foot' }, restoreBtn),
    );

    async function load() {
        try {
            const items = await api(`/api/pads/${sync.padId}/checkpoints`);
            list.replaceChildren(
                ...items.map((cp) =>
                    h(
                        'li',
                        {},
                        h(
                            'button',
                            { class: 'history-item', 'data-id': cp.id, onclick: () => select(cp) },
                            h('span', {}, formatTime(cp.created_at)),
                            h('span', { class: 'muted' }, cp.kind === 'restore' ? 'Restored' : cp.title || 'Untitled'),
                        ),
                    ),
                ),
            );
            if (items.length === 0)
                list.append(
                    h(
                        'li',
                        { class: 'muted empty' },
                        'No saved versions yet. Versions are saved a minute after editing stops.',
                    ),
                );
        } catch (err) {
            toast(err.message);
        }
    }

    async function select(cp) {
        try {
            const { text } = await api(`/api/pads/${sync.padId}/checkpoints/${cp.id}`);
            selected = text;
            for (const b of list.querySelectorAll('.history-item'))
                b.classList.toggle('selected', b.dataset.id === String(cp.id));
            renderInto(preview, text, { copyButtons: true });
            restoreBtn.disabled = false;
        } catch (err) {
            toast(err.message);
        }
    }

    restoreBtn.addEventListener('click', async () => {
        if (selected === null) return;
        restoreBtn.disabled = true;
        await sync.restore(selected);
        toast('Version restored. The restore can be undone from the history as well.');
        load();
    });

    function close() {
        drawer.remove();
        sync.removeEventListener('checkpoint', load);
    }

    sync.addEventListener('checkpoint', load);
    document.body.append(drawer);
    load();
    return close;
}
