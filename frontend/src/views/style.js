// The site style at /admin/style, admins only: the site's own CSS (and title, in front matter), edited like
// a pad. The page itself shows the site without the published style, so a broken one cannot hide this
// editor; what is being typed applies to this page at once (switchable), and "Publish" applies it for
// everyone (Styles on the server, sitestyle.js in every open page). Not shared live like a pad: the draft
// stays in this browser until it is published.

import * as Y from 'yjs';
import { Awareness } from 'y-protocols/awareness';
import { css } from '@codemirror/lang-css';
import { api, ApiError } from '../api.js';
import { h, icon, timeAgo, toast } from '../dom.js';
import { applyEdits, createEditor } from '../editor.js';
import { formatCss, textEdits } from '../format.js';
import { cssOf, titleOf } from '../frontmatter.js';
import { getStyleDraft, getStylePreview, getView, setStyleDraft, setStylePreview, setView } from '../local.js';
import { renderInto } from '../markdown.js';
import { navigate } from '../router.js';
import { publishedSiteStyle, siteTitle, suspendSiteStyle } from '../sitestyle.js';
import { codeThemePicker, colorModePicker } from '../theme.js';
import { versionDrawer } from './history.js';

/** A bit of everything a pad can show, to see the style on (the preview pane). */
const SAMPLE = `# Heading

Some text with a [link](https://example.com), **bold**, *italic*, \`inline code\` and ==highlighted== words.

## Lists and tasks

- one
- two
    - nested
- [x] done
- [ ] to do

> A quote, with a line in the accent color.

:::info Note
A callout. There are also success, warning and danger.
:::

| Name  | Value |
| ----- | ----: |
| one   |     1 |
| two   |     2 |

\`\`\`js
// code blocks use the code colors from the status bar
function greet(name) {
    return \`Hello \${name}\`;
}
\`\`\`
`;

const OVERWRITE =
    'Someone else published a style since you started. Publish yours anyway? Theirs stays in the history.';

export function styleView(root) {
    const restoreSiteStyle = suspendSiteStyle();
    const previewStyle = h('style', { id: 'style-preview' });
    document.head.append(previewStyle);
    const versions = new EventTarget(); // "checkpoint" when the list of published versions changed

    const doc = new Y.Doc();
    const text = doc.getText('css');
    const awareness = new Awareness(doc);
    awareness.setLocalState(null); // nobody else is here: no cursors
    const local = { doc, text, awareness };

    let published = null; // {source, hash}: what is in use; before the first publish the template, hash ''
    let lastPublishedAt = null;
    // ?nocustom: a style that hides this page would also hide the switch, so start without trying it out
    let previewOn = !new URLSearchParams(location.search).has('nocustom') && getStylePreview();
    let publishing = false;
    let editor = null;
    let closeHistory = null;
    let disposed = false;

    const editorPane = h('section', { class: 'pane editor-pane', 'aria-label': 'Style' });
    const sample = h('article', { class: 'markdown' });
    const previewPane = h('section', { class: 'pane preview-pane', 'aria-label': 'Example pad' }, sample);
    const main = h('main', { class: 'pad-main' }, editorPane, previewPane);
    const statusEl = h('span', { class: 'status' });
    const publishedEl = h('span', { class: 'push' });

    const views = { editor: 'Editor', split: 'Split', preview: 'Example' };
    const viewButtons = Object.entries(views).map(([v, label]) =>
        h('button', { class: 'seg-btn', 'data-view': v, onclick: () => applyView(v) }, label),
    );
    function applyView(v) {
        main.dataset.view = v;
        viewButtons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.view === v)));
        setView(v);
    }

    const previewButton = h(
        'button',
        {
            class: 'btn small',
            'aria-pressed': String(previewOn),
            title: 'Show this page with the style being edited. Switch it off if the style hides what you need.',
            onclick: () => {
                previewOn = !previewOn;
                setStylePreview(previewOn);
                previewButton.setAttribute('aria-pressed', String(previewOn));
                applyPreview();
            },
        },
        'Try it here',
    );
    const publishButton = h('button', { class: 'btn primary', onclick: () => publish() }, 'Publish');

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
                    h('span', { class: 'pad-title' }, 'Site style'),
                ),
                h('div', { class: 'seg', role: 'group', 'aria-label': 'View' }, viewButtons),
                h(
                    'div',
                    { class: 'head-right' },
                    previewButton,
                    h(
                        'button',
                        {
                            class: 'icon-btn',
                            'aria-label': 'Format the CSS',
                            title: 'Format the CSS (Shift+Alt+F)',
                            onclick: () => format().catch((err) => toast(`Could not format: ${err.message}`)),
                        },
                        icon('format'),
                    ),
                    h(
                        'button',
                        { class: 'icon-btn', 'aria-label': 'History', title: 'History', onclick: toggleHistory },
                        icon('history'),
                    ),
                    publishButton,
                ),
            ),
            main,
            h(
                'footer',
                { class: 'pad-foot' },
                statusEl,
                h('span', {}, 'Only admins see this page. It shows the site without its published style.'),
                publishedEl,
                colorModePicker(),
                codeThemePicker(),
            ),
        ),
    );
    applyView(getView());
    renderInto(sample, SAMPLE, { copyButtons: true });
    const redraw = () => renderInto(sample, SAMPLE, { copyButtons: true });
    window.addEventListener('themechange', redraw);
    document.title = `Site style · ${siteTitle()}`;
    const ticker = setInterval(renderStatus, 30_000);

    start();

    async function start() {
        let current;
        try {
            current = await api('/api/style');
        } catch (err) {
            statusEl.textContent = `Could not load the style: ${err.message}`;
            return;
        }
        if (disposed) return;
        published = { source: current.source, hash: current.hash };
        let source = current.source;
        const draft = getStyleDraft();
        if (draft && draft.text !== current.source) {
            source = draft.text;
            toast(
                draft.base === current.hash
                    ? 'Your unpublished changes are back.'
                    : 'Your unpublished changes are back, but someone published another style meanwhile: see the history.',
            );
        }
        text.insert(0, source);
        loadPublishedTime();

        editor = createEditor(editorPane, local, {
            readOnly: false,
            onFormat: () => format().catch((err) => toast(`Could not format: ${err.message}`)),
            language: { extension: css(), label: 'CSS editor' },
        });
        let saveTimer = null;
        text.observe(() => {
            clearTimeout(saveTimer);
            saveTimer = setTimeout(changed, 150);
        });
        changed();
        editor.focus();
    }

    async function loadPublishedTime() {
        try {
            lastPublishedAt = (await api('/api/style/versions'))[0]?.created_at ?? null;
        } catch {
            lastPublishedAt = null;
        }
        renderStatus();
    }

    function changed() {
        setStyleDraft(dirty() ? { text: text.toString(), base: published.hash } : null);
        applyPreview();
        renderStatus();
    }

    function applyPreview() {
        const source = text.toString();
        previewStyle.textContent = previewOn ? cssOf(source) : '';
        document.title = `Site style · ${(previewOn && titleOf(source)) || siteTitle()}`;
    }

    function dirty() {
        return published !== null && text.toString() !== published.source;
    }

    function renderStatus() {
        if (publishing) statusEl.textContent = 'Publishing…';
        else if (published === null) statusEl.textContent = 'Loading…';
        else if (dirty()) statusEl.textContent = 'Unpublished changes';
        else statusEl.textContent = published.hash ? 'Published' : 'Not published yet';
        publishedEl.textContent = lastPublishedAt ? `Last published ${timeAgo(lastPublishedAt * 1000)}` : '';
    }

    /** Tidies the text with Prettier as small edits (Ctrl+Z undoes it); throws when Prettier cannot read it. */
    async function format({ quiet = false } = {}) {
        const before = text.toString();
        const formatted = await formatCss(before);
        if (text.toString() !== before) return format({ quiet }); // typed meanwhile
        const edits = textEdits(before, formatted);
        if (edits.length === 0) {
            if (!quiet) toast('Already formatted');
            return;
        }
        applyEdits(editor, local, edits);
    }

    async function publish() {
        if (!editor || publishing) return;
        publishing = true;
        publishButton.disabled = true;
        renderStatus();
        try {
            try {
                await format({ quiet: true });
            } catch (err) {
                toast(`Not published, Prettier cannot read it: ${err.message.split('\n')[0]}`);
                return;
            }
            const source = text.toString();
            let style = null;
            for (let force = false; style === null; force = true) {
                try {
                    style = await api('/api/style', { method: 'POST', json: { source, base: published.hash, force } });
                } catch (err) {
                    const conflict = err instanceof ApiError && err.status === 409 && !force;
                    if (!conflict) toast(`Not published: ${err.message}`);
                    if (!conflict || !confirm(OVERWRITE)) return;
                }
            }
            published = { source, hash: style.hash };
            lastPublishedAt = Math.floor(Date.now() / 1000);
            changed(); // what was typed while it was sent stays a draft
            publishedSiteStyle(style);
            versions.dispatchEvent(new Event('checkpoint'));
            toast('Published. Open pages switch to it within a minute.');
        } finally {
            publishing = false;
            publishButton.disabled = false;
            applyPreview();
            renderStatus();
        }
    }

    function toggleHistory() {
        if (closeHistory) {
            closeHistory();
            closeHistory = null;
            return;
        }
        closeHistory = versionDrawer({
            list: async () =>
                (await api('/api/style/versions')).map((v, i) => ({
                    id: v.id,
                    time: v.created_at,
                    label: (i === 0 ? 'In use' : 'Published') + (v.title ? ` · ${v.title}` : ''),
                })),
            get: async (id) => (await api(`/api/style/versions/${id}`)).source,
            current: () => text.toString(),
            render: (el, source) => el.replaceChildren(h('pre', {}, h('code', {}, source))),
            restore: async (source) => {
                applyEdits(editor, local, textEdits(text.toString(), source));
                toast('Back in the editor. Publish it to use it again.');
            },
            restoreLabel: 'Load into the editor',
            empty: 'Nothing published yet.',
            changes: versions,
        });
    }

    return () => {
        disposed = true;
        closeHistory?.();
        clearInterval(ticker);
        window.removeEventListener('themechange', redraw);
        editor?.destroy();
        awareness.destroy();
        doc.destroy();
        previewStyle.remove();
        restoreSiteStyle();
        document.title = siteTitle();
    };
}
