// The Markdown guide at /help: a document shipped with the app (help.md), shown like a pad in
// split view, read-only. It never talks to the server, so nobody can change it.

import * as Y from 'yjs';
import { Awareness } from 'y-protocols/awareness';
import { h } from '../dom.js';
import { createEditor } from '../editor.js';
import { getView, setView } from '../local.js';
import { renderInto } from '../markdown.js';
import { navigate } from '../router.js';
import { coupleScrolling } from '../scrollsync.js';
import { codeThemePicker, colorModePicker } from '../theme.js';
import { siteTitle } from '../sitestyle.js';
import guide from '../help.md';

export function helpView(root) {
    const doc = new Y.Doc();
    const text = doc.getText('md');
    text.insert(0, guide);
    const awareness = new Awareness(doc);
    awareness.setLocalState(null); // nobody else is here: no cursors

    const editorPane = h('section', { class: 'pane editor-pane', 'aria-label': 'Markdown source' });
    const preview = h('article', { class: 'markdown' });
    const previewPane = h('section', { class: 'pane preview-pane', 'aria-label': 'Result' }, preview);
    const main = h('main', { class: 'pad-main' }, editorPane, previewPane);

    const views = { editor: 'Source', split: 'Split', preview: 'Result' };
    const viewButtons = Object.entries(views).map(([v, label]) =>
        h('button', { class: 'seg-btn', 'data-view': v, onclick: () => applyView(v) }, label),
    );
    function applyView(v) {
        main.dataset.view = v;
        viewButtons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.view === v)));
        setView(v);
    }

    root.append(
        h(
            'div',
            { class: 'pad' },
            h(
                'header',
                { class: 'pad-head' },
                h(
                    'div',
                    { class: 'head-left' },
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
                    h('span', { class: 'sep', 'aria-hidden': 'true' }, '/'),
                    h('span', { class: 'pad-title' }, 'Markdown guide'),
                ),
                h('div', { class: 'seg', role: 'group', 'aria-label': 'View' }, viewButtons),
                h('div', { class: 'head-right' }),
            ),
            main,
            h(
                'footer',
                { class: 'pad-foot' },
                h('span', {}, 'Read-only example: open a pad to try things out'),
                h('span', { class: 'push' }),
                colorModePicker(),
                codeThemePicker(),
            ),
        ),
    );

    const editor = createEditor(
        editorPane,
        { text, awareness },
        {
            readOnly: true,
            readOnlyReason: 'This guide is a read-only example. Open a new pad to try things out.',
        },
    );
    renderInto(preview, guide, { copyButtons: true });
    // diagrams are drawn in the colors of the mode: draw them again when it changes
    const redraw = () => renderInto(preview, guide, { copyButtons: true });
    window.addEventListener('themechange', redraw);
    const scrolling = coupleScrolling(editor, previewPane, () => main.dataset.view === 'split');
    applyView(getView());
    scrolling.sync();
    document.title = `Markdown guide · ${siteTitle()}`;

    return () => {
        window.removeEventListener('themechange', redraw);
        scrolling.dispose();
        editor.destroy();
        awareness.destroy();
        doc.destroy();
        document.title = siteTitle();
    };
}
