// History drawer: list of checkpoints, preview of one (as rendered, or as the changes since then),
// restore as a normal edit.

import { api } from '../api.js';
import { formatTime, h, icon, toast } from '../dom.js';
import { diffLines } from '../format.js';
import { renderInto } from '../markdown.js';

/** Unchanged lines shown around a change; longer unchanged stretches collapse to a "… N unchanged lines" row. */
const CONTEXT = 3;

/** The changes from $before to $after as +/- lines. */
function renderDiff(el, before, after) {
    const ops = diffLines(before, after);
    if (!ops.some((o) => o.type !== 'same')) {
        el.replaceChildren(h('p', { class: 'muted' }, 'No changes since this version.'));
        return;
    }
    const near = ops.map(() => false);
    ops.forEach((o, i) => {
        if (o.type === 'same') return;
        for (let k = Math.max(0, i - CONTEXT); k <= Math.min(ops.length - 1, i + CONTEXT); k++) near[k] = true;
    });
    const rows = [];
    let skipped = 0;
    const flush = () => {
        if (skipped)
            rows.push(h('div', { class: 'diff-skip' }, `… ${skipped} unchanged line${skipped === 1 ? '' : 's'}`));
        skipped = 0;
    };
    ops.forEach((o, i) => {
        if (o.type === 'same' && !near[i]) return skipped++;
        flush();
        const sign = { same: ' ', del: '−', add: '+' }[o.type];
        rows.push(
            h('div', { class: `diff-line diff-${o.type}` }, h('span', { class: 'diff-sign' }, sign), o.text || ' '),
        );
    });
    flush();
    el.replaceChildren(...rows);
}

/**
 * @param {import('../sync.js').PadSync} sync
 * @param {boolean} canWrite
 */
export function historyDrawer(sync, canWrite) {
    const list = h('ol', { class: 'history-list' });
    const preview = h('div', { class: 'history-preview markdown' });
    const diff = h('div', { class: 'history-diff', hidden: true, 'aria-label': 'Changes since this version' });
    let showChanges = false;
    const modeButtons = ['Version', 'Changes since'].map((label, i) =>
        h(
            'button',
            {
                class: 'seg-btn',
                'aria-pressed': String(i === 0),
                onclick: () => {
                    showChanges = i === 1;
                    modeButtons.forEach((b, k) => b.setAttribute('aria-pressed', String(k === i)));
                    show();
                },
            },
            label,
        ),
    );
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
        h(
            'div',
            { class: 'drawer-body' },
            list,
            h('div', { class: 'seg history-mode', role: 'group', 'aria-label': 'Show' }, modeButtons),
            preview,
            diff,
        ),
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
            show();
            restoreBtn.disabled = false;
        } catch (err) {
            toast(err.message);
        }
    }

    function show() {
        preview.hidden = showChanges;
        diff.hidden = !showChanges;
        if (selected === null) return;
        if (showChanges) renderDiff(diff, selected, sync.text.toString());
        else renderInto(preview, selected, { copyButtons: true });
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
