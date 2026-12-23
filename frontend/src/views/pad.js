// The pad screen: toolbar, editor and/or preview, status bar.

import { api, loadMe } from '../api.js';
import { h, icon, menuButton, timeAgo, toast } from '../dom.js';
import { applyEdits, createEditor, insertAtCursor } from '../editor.js';
import { getColor, getName, getView, rememberPad, setPresenterToken, setView } from '../local.js';
import { navigate } from '../router.js';
import { findBox } from '../checkboxes.js';
import { downloadHtml, downloadMarkdown, printPad } from '../export.js';
import { formatMarkdown, textEdits } from '../format.js';
import { renderInto } from '../markdown.js';
import { coupleScrolling } from '../scrollsync.js';
import { siteTitle } from '../sitestyle.js';
import { PadSync } from '../sync.js';
import { codeThemePicker, colorModePicker } from '../theme.js';
import { showTitleInUrl, titleOf } from '../titlehash.js';
import { padTagBar } from '../tags.js';
import { setBusyCheck } from '../version.js';
import { deletePad, padListDialog } from './admin.js';
import { historyDrawer } from './history.js';
import { joinDialog, nameDialog } from './join.js';

const ACCESS_LABEL = {
    public: 'Public, anyone can edit',
    'public-read': 'Public read, login to edit',
    private: 'Private',
};

/** Shown in front of the tab title while someone else edits the pad, until TYPING_SHOWN_FOR ms after their last edit. */
const TYPING_FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
const TYPING_SHOWN_FOR = 3000;

export function padView(root, me, padId) {
    let sync = null;
    let editor = null;
    let closeHistory = null;
    let scrolling = null; // coupled scrolling in split view
    const timers = [];
    let disposed = false;

    start();

    async function start() {
        if (!getName() || !me.can_read) {
            me = await joinDialog(me);
            if (disposed) return;
        }
        if (!me.can_read) return navigate('/', { replace: true });
        build();
    }

    function build() {
        const canWrite = me.can_write;
        const canUpload = canWrite && me.uploads !== 'off';
        sync = new PadSync(padId, { canWrite, sendDelay: me.send_delay_ms });
        sync.awareness.setLocalStateField('user', { name: getName(), ...getColor() });

        const titleEl = h('span', { class: 'pad-title' }, 'Untitled');
        const editorPane = h('section', { class: 'pane editor-pane', 'aria-label': 'Editor' });
        const previewPane = h('section', { class: 'pane preview-pane', 'aria-label': 'Preview' });
        const preview = h('article', { class: 'markdown' });
        previewPane.append(preview);
        const avatars = h('div', { class: 'avatars' });
        const statusEl = h('span', { class: 'status' });
        const onlineEl = h('span', {});
        const checkpointEl = h('span', { class: 'push' });
        const fileInput = h('input', {
            type: 'file',
            accept: 'image/png,image/jpeg,image/gif,image/webp',
            hidden: true,
            multiple: true,
        });

        // --- view switch
        const views = ['editor', 'split', 'preview'];
        const viewLabels = { editor: 'Editor', split: 'Split', preview: 'Preview' };
        const viewButtons = views.map((v) =>
            h('button', { class: 'seg-btn', 'data-view': v, onclick: () => applyView(v) }, viewLabels[v]),
        );
        const main = h('main', { class: 'pad-main' }, editorPane, previewPane);
        function applyView(v) {
            main.dataset.view = v;
            viewButtons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.view === v)));
            setView(v);
            if (v !== 'editor') renderPreview();
        }

        // --- admin menu
        const adminMenu =
            me.role === 'admin' &&
            menuButton('Admin ▾', [
                { label: 'All pads', onSelect: () => padListDialog({ canDelete: true, canSearch: me.can_search }) },
                { label: 'Site style', onSelect: () => navigate('/admin/style') },
                {
                    label: 'Delete this pad',
                    danger: true,
                    onSelect: async () => {
                        if (await deletePad(padId, sync.title)) navigate('/');
                    },
                },
            ]);
        if (adminMenu) timers.push(adminMenu.dispose);
        const failed = (err) => toast(`Could not create the download: ${err.message}`);
        const downloadMenu = menuButton(
            'Download',
            [
                { label: 'Markdown (.md)', onSelect: () => downloadMarkdown(sync.title, sync.text.toString()) },
                {
                    label: 'Web page (.html)',
                    onSelect: () => downloadHtml(sync.title, sync.text.toString()).catch(failed),
                },
                { label: 'Print or save as PDF', onSelect: () => printPad(sync.text.toString()).catch(failed) },
            ],
            { iconName: 'download' },
        );
        timers.push(downloadMenu.dispose);

        const header = h(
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
                titleEl,
            ),
            h('div', { class: 'seg', role: 'group', 'aria-label': 'View' }, viewButtons),
            h(
                'div',
                { class: 'head-right' },
                avatars,
                canUpload &&
                    h(
                        'button',
                        {
                            class: 'icon-btn',
                            'aria-label': 'Upload image',
                            title: 'Upload image',
                            onclick: () => fileInput.click(),
                        },
                        icon('image'),
                    ),
                canWrite &&
                    h(
                        'button',
                        {
                            class: 'icon-btn',
                            'aria-label': 'Format the Markdown',
                            title: 'Format the Markdown (Shift+Alt+F)',
                            onclick: formatPad,
                        },
                        icon('format'),
                    ),
                h(
                    'button',
                    { class: 'icon-btn', 'aria-label': 'History', title: 'History', onclick: toggleHistory },
                    icon('history'),
                ),
                downloadMenu.element,
                // opens in a new tab, so the pad stays open
                h(
                    'a',
                    {
                        class: 'icon-btn',
                        href: '/help',
                        target: '_blank',
                        'aria-label': 'Markdown guide',
                        title: 'Markdown guide',
                    },
                    icon('help'),
                ),
                h('button', { class: 'btn primary', onclick: startPresentation }, icon('present', 14), 'Present'),
                adminMenu && adminMenu.element,
                // admins have it in their menu
                !adminMenu &&
                    me.can_list &&
                    h(
                        'button',
                        {
                            class: 'btn small ghost',
                            onclick: () => padListDialog({ canDelete: false, canSearch: me.can_search }),
                        },
                        'All pads',
                    ),
                me.role === 'anon'
                    ? me.access !== 'public' && h('button', { class: 'btn small', onclick: login }, 'Log in')
                    : h('button', { class: 'btn small ghost', onclick: logout }, 'Log out'),
            ),
        );

        const footer = h(
            'footer',
            { class: 'pad-foot' },
            statusEl,
            onlineEl,
            h('span', {}, ACCESS_LABEL[me.access] + (canWrite ? '' : ' · read only')),
            checkpointEl,
            colorModePicker(),
            codeThemePicker(),
        );

        // --- preview
        /** A checkbox in the preview was clicked: flip that "[ ]" / "[x]" in the text, as a normal edit. */
        function toggleBox(start, end, index, checked) {
            const pos = findBox(sync.text.toString(), start, end, index);
            if (pos === -1) return renderPreview(); // the text changed meanwhile; show its current state
            sync.doc.transact(() => {
                sync.text.delete(pos, 1);
                sync.text.insert(pos, checked ? 'x' : ' ');
            });
        }
        /** Tidies the Markdown with Prettier, applied as small edits (see format.js); Ctrl+Z undoes it. */
        async function formatPad() {
            try {
                // Prettier works on a copy: if someone types meanwhile, format the new text again
                for (let attempt = 0; attempt < 3; attempt++) {
                    const text = sync.text.toString();
                    const formatted = await formatMarkdown(text);
                    if (sync.text.toString() !== text) continue;
                    const edits = textEdits(text, formatted);
                    if (edits.length === 0) return toast('Already formatted');
                    applyEdits(editor, sync, edits);
                    return;
                }
                toast('The pad keeps changing, try again in a moment');
            } catch (err) {
                toast(`Could not format: ${err.message}`);
            }
        }
        let previewTimer = null;
        function renderPreview() {
            clearTimeout(previewTimer);
            previewTimer = null;
            if (main.dataset.view !== 'editor') {
                renderInto(preview, sync.text.toString(), {
                    onToggle: canWrite ? toggleBox : undefined,
                    copyButtons: true,
                });
                scrolling?.sync();
            }
        }
        // diagrams are drawn in the colors of the mode: draw them again when it changes
        window.addEventListener('themechange', renderPreview);
        timers.push(() => window.removeEventListener('themechange', renderPreview));
        sync.text.observe(() => {
            if (!previewTimer) previewTimer = setTimeout(renderPreview, 150);
            const title = titleOf(sync.text.toString());
            if (title !== sync.title) {
                sync.title = title;
                renderTitle();
            }
        });

        // the pad's tags, for those who may see them (tags.js); someone else's change arrives as an event
        const tagBar = me.can_see_tags && padTagBar(padId, { canEdit: me.can_edit_tags });
        if (tagBar) sync.addEventListener('tags', tagBar.refresh);

        root.append(h('div', { class: 'pad' }, header, tagBar && tagBar.element, main, footer, fileInput));
        applyView(getView());

        // --- status
        const STATUS = {
            connecting: 'Connecting…',
            synced: 'Synced',
            sending: 'Saving…',
            offline: 'Offline, retrying',
            deleted: 'Deleted',
        };
        function renderStatus() {
            statusEl.replaceChildren(
                h('span', { class: `dot ${sync.status}`, 'aria-hidden': 'true' }),
                STATUS[sync.status],
            );
            if (sync.status === 'deleted') showDeleted();
        }
        function renderPresence() {
            const states = [...sync.awareness.getStates().entries()].filter(([, s]) => s.user);
            onlineEl.textContent = `${states.length} online`;
            // own avatar first; it is a button to change the name
            states.sort(([a], [b]) => (b === sync.doc.clientID) - (a === sync.doc.clientID));
            avatars.replaceChildren(
                ...states.slice(0, 6).map(([id, s]) => {
                    const initial = (s.user.name || '?').slice(0, 1).toUpperCase();
                    return id === sync.doc.clientID
                        ? h(
                              'button',
                              {
                                  class: 'avatar',
                                  style: `background:${s.user.color}`,
                                  title: `${s.user.name} (you), click to change your name`,
                                  'aria-label': `Your name: ${s.user.name}. Change`,
                                  onclick: changeName,
                              },
                              initial,
                          )
                        : h(
                              'span',
                              { class: 'avatar', style: `background:${s.user.color}`, title: s.user.name },
                              initial,
                          );
                }),
            );
            avatars.setAttribute('aria-label', `${states.length} people online`);
        }
        // While someone else types, a spinner runs in front of the tab title, so a tab in the background
        // shows that the pad is being edited. In front: the end of a long title gets cut off in the tab bar.
        let othersTypingUntil = 0;
        let spinner = null;
        let frame = 0;
        function documentTitle() {
            const title = `${sync.title || 'Untitled'} · ${siteTitle()}`;
            return spinner ? `${TYPING_FRAMES[frame]} ${title}` : title;
        }
        sync.addEventListener('remote-edit', () => {
            othersTypingUntil = Date.now() + TYPING_SHOWN_FOR;
            if (spinner) return;
            // background tabs run timers at most once a second: the spinner then simply turns slower
            spinner = setInterval(() => {
                frame = (frame + 1) % TYPING_FRAMES.length;
                if (Date.now() > othersTypingUntil) {
                    clearInterval(spinner);
                    spinner = null;
                }
                document.title = documentTitle();
            }, 150);
            document.title = documentTitle();
        });
        timers.push(() => clearInterval(spinner));
        function renderTitle() {
            titleEl.textContent = sync.title || 'Untitled';
            document.title = documentTitle();
            rememberPad(padId, sync.title);
            showTitleInUrl(sync.title);
        }
        function renderCheckpoint() {
            checkpointEl.textContent = sync.lastCheckpointAt
                ? `Last saved version ${timeAgo(sync.lastCheckpointAt)}`
                : '';
        }
        sync.addEventListener('status', renderStatus);
        sync.addEventListener('presence', renderPresence);
        sync.addEventListener('checkpoint', renderCheckpoint);
        timers.push(setInterval(renderCheckpoint, 30_000));

        sync.addEventListener(
            'loaded',
            () => {
                editor = createEditor(editorPane, sync, {
                    readOnly: !canWrite,
                    readOnlyReason: 'You can only read this pad. Log in (top right) to edit it.',
                    onPaste: canUpload ? upload : explainNoUpload,
                    onFormat: canWrite ? formatPad : undefined,
                });
                scrolling = coupleScrolling(editor, previewPane, () => main.dataset.view === 'split');
                timers.push(() => scrolling.dispose());
                renderPreview();
                sync.title = titleOf(sync.text.toString());
                renderTitle();
            },
            { once: true },
        );

        renderStatus();
        renderPresence();
        sync.connect();
        // an automatic reload (deploy, config change) waits until all edits have reached the server
        setBusyCheck(() => sync.hasUnsavedChanges());
        timers.push(() => setBusyCheck(null));
        window.phpadSync = sync; // lets end-to-end tests save a history version without waiting

        async function changeName() {
            const name = await nameDialog();
            if (name) sync.awareness.setLocalStateField('user', { name, ...getColor() });
        }

        // closing the tab: warn about unsent edits, and take our cursor away right now
        function onBeforeUnload(e) {
            if (sync.hasUnsavedChanges()) {
                e.preventDefault();
                e.returnValue = '';
            }
        }
        function onPageHide() {
            sync.leave();
        }
        function onPageShow(e) {
            if (e.persisted) sync.awareness.setLocalStateField('user', { name: getName(), ...getColor() }); // back from bfcache
        }
        // switching to another tab: the cursor disappears for the others, the user stays online;
        // back in the tab, the editor regains focus and y-codemirror shows the cursor again
        function onVisibilityChange() {
            if (document.visibilityState === 'hidden') sync.hideCursor();
        }
        window.addEventListener('beforeunload', onBeforeUnload);
        window.addEventListener('pagehide', onPageHide);
        window.addEventListener('pageshow', onPageShow);
        document.addEventListener('visibilitychange', onVisibilityChange);
        timers.push(() => {
            window.removeEventListener('beforeunload', onBeforeUnload);
            window.removeEventListener('pagehide', onPageHide);
            window.removeEventListener('pageshow', onPageShow);
            document.removeEventListener('visibilitychange', onVisibilityChange);
        });

        // --- uploads
        fileInput.addEventListener('change', () => {
            upload([...fileInput.files]);
            fileInput.value = '';
        });
        // pasting an image when uploads are not possible: say why instead of silently doing nothing
        function explainNoUpload() {
            if (!canWrite) toast('This pad is read-only for you, so images cannot be pasted.');
            else if (me.role === 'anon') toast('Log in to paste images.');
            else toast('Image uploads are switched off on this server ("uploads" in config.json).');
        }

        async function upload(files) {
            for (const file of files) {
                const form = new FormData();
                form.append('image', file);
                try {
                    const { url } = await api(`/api/pads/${padId}/uploads`, { method: 'POST', body: form });
                    const alt = file.name.replace(/\.[^.]+$/, '').replace(/[[\]]/g, '') || 'image';
                    if (editor) insertAtCursor(editor, `![${alt}](${url})\n`);
                } catch (err) {
                    toast(`Upload failed: ${err.message}`);
                }
            }
        }

        function toggleHistory() {
            if (closeHistory) {
                closeHistory();
                closeHistory = null;
            } else {
                const close = historyDrawer(sync, canWrite);
                closeHistory = () => close();
            }
        }

        async function startPresentation() {
            try {
                // the slides load the pad from the server: edits still waiting for the send delay go first
                if (sync.hasUnsavedChanges()) await sync.flushNow();
                const { id, token } = await api(`/api/pads/${padId}/presentations`, { method: 'POST' });
                setPresenterToken(id, token);
                navigate(`/p/${padId}/present/${id}`);
            } catch (err) {
                toast(err.message);
            }
        }

        async function login() {
            await joinDialog(me, { askName: false, forcePassword: true });
            me = await loadMe();
            navigate(location.pathname, { replace: true });
        }

        async function logout() {
            await api('/api/logout', { method: 'POST' });
            navigate(location.pathname, { replace: true });
        }

        function showDeleted() {
            if (root.querySelector('.deleted-overlay')) return;
            root.append(
                h(
                    'div',
                    { class: 'overlay deleted-overlay' },
                    h(
                        'div',
                        { class: 'card' },
                        ...(sync.loaded
                            ? [
                                  h('h1', {}, 'This pad was deleted'),
                                  h(
                                      'p',
                                      { class: 'muted' },
                                      'An admin deleted it, together with its history and images.',
                                  ),
                              ]
                            : [
                                  h('h1', {}, 'This pad does not exist'),
                                  h('p', { class: 'muted' }, 'It was deleted, or the link is wrong.'),
                              ]),
                        h('div', { class: 'actions' }, h('a', { class: 'btn primary', href: '/' }, 'Go to start page')),
                    ),
                ),
            );
        }
    }

    return () => {
        disposed = true;
        closeHistory?.();
        for (const t of timers) typeof t === 'function' ? t() : clearInterval(t);
        editor?.destroy();
        sync?.disconnect();
        document.title = siteTitle();
        delete window.phpadSync;
    };
}
