// Coupled scrolling of editor and preview in split view, like HedgeDoc.
//
// The preview's block elements carry data-line, the source line they start on (sourceLines() below).
// Scrolling one side finds the source position at its top edge and scrolls the other side to the
// same position, interpolating between the two nearest marked blocks. Only the side the user is
// working with leads; the other only follows, so the two never push each other back and forth.

/** markdown-it plugin: data-line="<0-based source line>" on every block that knows where it comes from. */
export function sourceLines(md) {
    md.core.ruler.push('source_lines', (state) => {
        for (const token of state.tokens) {
            if (token.map && (token.nesting === 1 || ['fence', 'code_block', 'hr'].includes(token.type))) {
                token.attrSet('data-line', String(token.map[0]));
            }
        }
    });
}

/**
 * @param {import('@codemirror/view').EditorView} view
 * @param {HTMLElement} preview the scrolling preview container
 * @param {() => boolean} active whether coupling applies now (split view)
 * @returns {{sync: () => void, dispose: () => void}} sync(): call after the preview was re-rendered
 */
export function coupleScrolling(view, preview, active) {
    const editor = view.scrollDOM;
    let leader = 'editor';

    // the side the user works with leads
    const lead = (side) => () => (leader = side);
    const events = ['pointerenter', 'wheel', 'pointerdown', 'touchstart', 'keydown', 'focusin'];
    const leadEditor = lead('editor');
    const leadPreview = lead('preview');
    for (const e of events) {
        view.dom.addEventListener(e, leadEditor, { passive: true });
        preview.addEventListener(e, leadPreview, { passive: true });
    }

    /** Marked preview blocks as [{line, top}], top relative to the preview's scroll content, in source order. */
    function anchors() {
        const base = preview.getBoundingClientRect().top - preview.scrollTop;
        const list = [{ line: 0, top: 0 }];
        for (const el of preview.querySelectorAll('[data-line]')) {
            const line = Number(el.dataset.line);
            const top = el.getBoundingClientRect().top - base;
            const last = list[list.length - 1];
            if (line > last.line && top >= last.top) list.push({ line, top });
        }
        list.push({ line: view.state.doc.lines, top: preview.scrollHeight });
        return list;
    }

    /** Source position (fractional, 0-based line) at the editor's top edge, and back. */
    function editorLine() {
        const height = editor.scrollTop - view.documentPadding.top;
        const block = view.lineBlockAtHeight(Math.max(0, height));
        const fraction = block.height ? Math.min(1, Math.max(0, (height - block.top) / block.height)) : 0;
        return view.state.doc.lineAt(block.from).number - 1 + fraction;
    }
    function scrollEditorTo(line) {
        const number = Math.min(view.state.doc.lines, Math.floor(line) + 1);
        const block = view.lineBlockAt(view.state.doc.line(number).from);
        editor.scrollTop = block.top + (line - (number - 1)) * block.height + view.documentPadding.top;
    }

    function interpolate(list, value, from, to) {
        for (let i = 0; i < list.length - 1; i++) {
            const a = list[i];
            const b = list[i + 1];
            if (value >= a[from] && value <= b[from]) {
                const span = b[from] - a[from];
                return a[to] + (span ? ((value - a[from]) / span) * (b[to] - a[to]) : 0);
            }
        }
        return list[list.length - 1][to];
    }

    function atEnd(el) {
        return el.scrollTop + el.clientHeight >= el.scrollHeight - 2;
    }

    function fromEditor() {
        if (!active()) return;
        preview.scrollTop = atEnd(editor) ? preview.scrollHeight : interpolate(anchors(), editorLine(), 'line', 'top');
    }
    function fromPreview() {
        if (!active()) return;
        if (atEnd(preview)) editor.scrollTop = editor.scrollHeight;
        else scrollEditorTo(interpolate(anchors(), preview.scrollTop, 'top', 'line'));
    }

    // one update per frame at most
    let frame = 0;
    const schedule = (fn) => () => {
        cancelAnimationFrame(frame);
        frame = requestAnimationFrame(fn);
    };
    const onEditorScroll = schedule(() => leader === 'editor' && fromEditor());
    const onPreviewScroll = schedule(() => leader === 'preview' && fromPreview());
    editor.addEventListener('scroll', onEditorScroll, { passive: true });
    preview.addEventListener('scroll', onPreviewScroll, { passive: true });

    return {
        // after a re-render the preview's layout changed: realign it with the editor
        sync: () => leader === 'editor' && fromEditor(),
        dispose() {
            cancelAnimationFrame(frame);
            editor.removeEventListener('scroll', onEditorScroll);
            preview.removeEventListener('scroll', onPreviewScroll);
            for (const e of events) {
                view.dom.removeEventListener(e, leadEditor);
                preview.removeEventListener(e, leadPreview);
            }
        },
    };
}
