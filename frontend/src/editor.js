// CodeMirror 6 bound to the pad's Y.Text. y-codemirror.next draws the remote cursors with
// name and color from each user's awareness state ({user: {name, color, colorLight}}).

import * as Y from 'yjs';
import { EditorState } from '@codemirror/state';
import {
    EditorView,
    keymap,
    lineNumbers,
    highlightActiveLine,
    highlightActiveLineGutter,
    drawSelection,
    dropCursor,
    highlightSpecialChars,
    rectangularSelection,
} from '@codemirror/view';
import { defaultKeymap, indentWithTab, selectAll } from '@codemirror/commands';
import {
    syntaxHighlighting,
    HighlightStyle,
    indentOnInput,
    bracketMatching,
    LanguageDescription,
} from '@codemirror/language';
import { tags as t } from '@lezer/highlight';
import { searchKeymap, highlightSelectionMatches } from '@codemirror/search';
import { markdown, markdownLanguage } from '@codemirror/lang-markdown';
import { languages } from '@codemirror/language-data'; // each language's parser loads only when a code block uses it
import { yCollab, yUndoManagerKeymap } from 'y-codemirror.next';
import { toast } from './dom.js';

const theme = EditorView.theme({
    '&': { height: '100%', backgroundColor: 'var(--surface)', color: 'var(--text)' },
    '.cm-scroller': { fontFamily: 'var(--mono)', fontSize: '13.5px', lineHeight: '1.75' },
    '.cm-content': { padding: '24px 0', caretColor: 'var(--text)' },
    '.cm-line': { padding: '0 24px 0 12px' },
    '.cm-gutters': { backgroundColor: 'var(--surface)', color: 'var(--faint)', border: 'none' },
    '.cm-activeLine, .cm-activeLineGutter': { backgroundColor: 'var(--active-line)' },
    '&.cm-focused .cm-cursor': { borderLeftColor: 'var(--text)' },
    '&.cm-focused .cm-selectionBackground, .cm-selectionBackground': { backgroundColor: 'var(--selection) !important' },
    '.cm-ySelectionInfo': {
        fontFamily: 'var(--sans)',
        fontSize: '11px',
        fontWeight: '500',
        padding: '1px 6px',
        borderRadius: '4px 4px 4px 0',
        opacity: '1',
        top: '-1.3em',
    },
});

/** Markdown source highlighting: structure through weight and muted markup, colors from the theme tokens. */
const highlight = HighlightStyle.define([
    { tag: t.heading1, fontWeight: '700', fontSize: '1.15em' },
    { tag: [t.heading2, t.heading3, t.heading4, t.heading5, t.heading6], fontWeight: '700' },
    { tag: t.strong, fontWeight: '700' },
    { tag: t.emphasis, fontStyle: 'italic' },
    { tag: t.strikethrough, textDecoration: 'line-through' },
    { tag: [t.processingInstruction, t.contentSeparator, t.punctuation], color: 'var(--faint)' },
    { tag: [t.link, t.url], color: 'var(--link)' },
    { tag: t.monospace, color: 'var(--code-fg)' },
    { tag: t.quote, color: 'var(--muted)' },
    { tag: t.list, color: 'var(--text)' },
    // inside fenced code blocks; the same token colors as the preview (style.css)
    { tag: [t.keyword, t.operatorKeyword, t.modifier, t.controlKeyword], color: 'var(--tok-keyword)' },
    { tag: [t.string, t.special(t.string), t.regexp], color: 'var(--tok-string)' },
    { tag: [t.comment, t.lineComment, t.blockComment, t.docComment], color: 'var(--tok-comment)', fontStyle: 'italic' },
    { tag: [t.number, t.bool, t.null, t.atom], color: 'var(--tok-number)' },
    { tag: [t.function(t.variableName), t.function(t.propertyName)], color: 'var(--tok-function)' },
    { tag: [t.typeName, t.className, t.namespace], color: 'var(--tok-type)' },
    { tag: [t.propertyName, t.attributeName], color: 'var(--tok-attr)' },
    { tag: [t.tagName], color: 'var(--tok-keyword)' },
]);

/** ```bash=100 names the language "bash"; the "=100" (first line number) is not part of it. */
function codeLanguage(info) {
    return LanguageDescription.matchLanguageName(languages, info.replace(/=.*$/, '').trim(), true);
}

/**
 * @param {HTMLElement} parent
 * @param {import('./sync.js').PadSync} sync
 * @param {{readOnly: boolean, onPaste?: (files: File[]) => void, onFormat?: () => void, readOnlyReason?: string, language?: {extension: import('@codemirror/state').Extension, label: string}}} options
 *   readOnlyReason: shown when someone tries to type into a read-only editor
 *   language: another language than Markdown (the site style is CSS, views/style.js), with the editor's name
 */
export function createEditor(parent, sync, { readOnly, onPaste, onFormat, readOnlyReason, language }) {
    const undoManager = new Y.UndoManager(sync.text);
    const view = new EditorView({
        parent,
        state: EditorState.create({
            doc: sync.text.toString(),
            extensions: [
                lineNumbers(),
                highlightActiveLineGutter(),
                highlightSpecialChars(),
                drawSelection(),
                dropCursor(),
                EditorState.allowMultipleSelections.of(true),
                indentOnInput(),
                syntaxHighlighting(highlight),
                bracketMatching(),
                rectangularSelection(),
                highlightActiveLine(),
                highlightSelectionMatches(),
                keymap.of([
                    // the shortcut of VS Code and others
                    { key: 'Shift-Alt-f', run: () => (onFormat ? (onFormat(), true) : false) },
                    ...yUndoManagerKeymap,
                    ...defaultKeymap,
                    ...searchKeymap,
                    indentWithTab,
                ]),
                language?.extension ?? markdown({ base: markdownLanguage, codeLanguages: codeLanguage }), // GitHub flavour: tables, ~~strike~~, task lists
                EditorView.lineWrapping,
                yCollab(sync.text, sync.awareness, { undoManager }),
                EditorState.readOnly.of(readOnly),
                EditorView.editable.of(!readOnly),
                EditorView.contentAttributes.of({ 'aria-label': language?.label ?? 'Markdown editor' }),
                // read-only, the text could not even take the focus: typing went to the page and nothing
                // told the person why. Focusable, an attempt to type explains it.
                readOnly ? EditorView.contentAttributes.of({ tabindex: '0', 'aria-readonly': 'true' }) : [],
                readOnly && readOnlyReason ? blockedEditNotice(readOnlyReason) : [],
                EditorView.domEventHandlers({
                    paste(event) {
                        const files = pastedImages(event.clipboardData);
                        if (files.length === 0 || !onPaste) return false;
                        event.preventDefault();
                        onPaste(files);
                        return true;
                    },
                }),
                theme,
            ],
        }),
    });
    // Ctrl+A anywhere in the editor selects its text, not the whole page. CodeMirror's own key handling
    // only works while the text has focus; a click on the line numbers or the empty space below the
    // text leaves the focus on the scroll container instead.
    view.dom.addEventListener('keydown', (event) => {
        if (event.key.toLowerCase() !== 'a' || !(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey)
            return;
        if (view.contentDOM.contains(event.target)) return; // CodeMirror's keymap handles it
        event.preventDefault();
        view.focus();
        selectAll(view);
    });
    undoManagers.set(view, undoManager);
    return view;
}

const undoManagers = new WeakMap();

/** Keys that would change the text: characters, Enter, Backspace, Delete, and cut, paste, undo, redo. */
function isEditKey(e) {
    if (e.ctrlKey || e.metaKey) return ['v', 'x', 'z', 'y'].includes(e.key.toLowerCase());
    return e.key.length === 1 || ['Enter', 'Backspace', 'Delete'].includes(e.key);
}

/** A notice when someone tries to change a read-only text, at most every few seconds. */
function blockedEditNotice(reason) {
    let shownAt = 0;
    const tell = () => {
        if (Date.now() - shownAt < 4000) return; // as long as the toast stays
        shownAt = Date.now();
        toast(reason);
    };
    return EditorView.domEventHandlers({
        keydown(e) {
            if (isEditKey(e)) tell();
            return false;
        },
        paste() {
            tell();
            return false;
        },
        drop() {
            tell();
            return false;
        },
    });
}

/**
 * Applies {from, remove, insert} edits (ascending, positions in the current text) as one change that
 * Ctrl+Z undoes on its own: Yjs merges changes less than half a second apart into one undo step, which
 * would also undo what was typed just before.
 */
export function applyEdits(view, sync, edits) {
    const undoManager = undoManagers.get(view);
    undoManager?.stopCapturing();
    sync.doc.transact(() => {
        for (const e of [...edits].reverse()) {
            sync.text.delete(e.from, e.remove);
            sync.text.insert(e.from, e.insert);
        }
    });
    undoManager?.stopCapturing();
}

/**
 * Images on the clipboard. Some browsers (e.g. Firefox with a screenshot) offer them only as
 * items of kind "file" and leave clipboardData.files empty, so items are checked first.
 */
function pastedImages(data) {
    if (!data) return [];
    const fromItems = [...(data.items || [])]
        .filter((item) => item.kind === 'file' && item.type.startsWith('image/'))
        .map((item) => item.getAsFile())
        .filter(Boolean);
    return fromItems.length ? fromItems : [...(data.files || [])].filter((f) => f.type.startsWith('image/'));
}

/** Inserts text at the main cursor (used for uploaded image links). */
export function insertAtCursor(view, text) {
    const { from, to } = view.state.selection.main;
    view.dispatch({ changes: { from, to, insert: text }, selection: { anchor: from + text.length } });
    view.focus();
}
