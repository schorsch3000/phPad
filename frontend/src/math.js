// Math with KaTeX: $inline$, $$display$$ (on one line, or $$ on lines of their own around it) and
// ```math blocks, as in HedgeDoc and GitHub. The markdown-it rules below only mark the TeX; renderMath()
// draws it afterwards. KaTeX (about 270 KB) loads only when a pad has math; its stylesheet is part of
// the app's, and its fonts load only when a formula needs them.
//
// Rules for $…$ (like Pandoc), so prices like "$5 and $10" stay text: the opening $ is not followed by a
// space, the closing $ is not preceded by a space and not followed by a digit. \$ is a dollar sign.

import DOMPurify from 'dompurify';

function placeholder(tex, display) {
    const tag = display ? 'div' : 'span';
    return { tag, html: `<${tag} class="math${display ? ' math-display' : ''}" data-math="">${escape(tex)}</${tag}>` };
}

const escape = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

function mathInline(state, silent) {
    const src = state.src;
    let pos = state.pos;
    if (src[pos] !== '$') return false;
    const display = src[pos + 1] === '$';
    const open = display ? 2 : 1;
    const start = pos + open;
    if (!display && (start >= state.posMax || /\s/.test(src[start]))) return false;
    // the closing delimiter, skipping escaped dollars
    let end = start;
    for (;;) {
        end = src.indexOf(display ? '$$' : '$', end);
        if (end === -1 || end >= state.posMax) return false;
        if (src[end - 1] === '\\') {
            end++;
            continue;
        }
        break;
    }
    if (end === start) return false;
    if (!display && (/\s/.test(src[end - 1]) || /\d/.test(src[end + 1] ?? ''))) return false;
    if (!silent) {
        const token = state.push('math_inline', 'math', 0);
        token.content = src.slice(start, end);
        token.markup = display ? '$$' : '$';
    }
    pos = end + open;
    state.pos = pos;
    return true;
}

function mathBlock(state, startLine, endLine, silent) {
    let pos = state.bMarks[startLine] + state.tShift[startLine];
    let max = state.eMarks[startLine];
    if (state.sCount[startLine] - state.blkIndent >= 4) return false; // indented code
    if (state.src.slice(pos, pos + 2) !== '$$') return false;
    pos += 2;
    let first = state.src.slice(pos, max);
    let last = '';
    let line = startLine;
    let found = false;
    if (first.trim().endsWith('$$')) {
        // $$ … $$ on one line
        first = first.trim().slice(0, -2);
        found = true;
    }
    while (!found) {
        line++;
        if (line >= endLine) return false; // not closed: not math
        pos = state.bMarks[line] + state.tShift[line];
        max = state.eMarks[line];
        if (pos < max && state.sCount[line] < state.blkIndent) return false;
        if (state.src.slice(pos, max).trim().endsWith('$$')) {
            last = state.src.slice(pos, max).trim().slice(0, -2);
            found = true;
        }
    }
    if (silent) return true;
    state.line = line + 1;
    const token = state.push('math_block', 'math', 0);
    token.block = true;
    token.content =
        (first.trim() ? first + '\n' : '') + state.getLines(startLine + 1, line, state.tShift[startLine], true) + last;
    token.map = [startLine, state.line];
    token.markup = '$$';
    return true;
}

/** markdown-it plugin: marks math for renderMath(). */
export function math(md) {
    md.inline.ruler.after('escape', 'math_inline', mathInline);
    md.block.ruler.before('fence', 'math_block', mathBlock, { alt: ['paragraph', 'reference', 'blockquote', 'list'] });
    md.renderer.rules.math_inline = (tokens, idx) => placeholder(tokens[idx].content, false).html;
    md.renderer.rules.math_block = (tokens, idx, _options, _env, slf) =>
        placeholder(tokens[idx].content.trim(), true).html.replace('<div ', `<div${slf.renderAttrs(tokens[idx])} `) +
        '\n';
}

/** ```math blocks (GitHub's way): the fence renderer hands them here. */
export function mathFence(tex, attrs) {
    return placeholder(tex.trim(), true).html.replace('<div ', `<div${attrs} `) + '\n';
}

let katex = null;
let katexLoad = null;
const cache = new Map();

/**
 * Draws every math placeholder in el. Cached formulas appear at once, the first ones once KaTeX has loaded.
 * mathml: as MathML, which browsers draw without KaTeX's stylesheet (for downloads). Resolves when drawn.
 */
export function renderMath(el, { mathml = false } = {}) {
    const boxes = [...el.querySelectorAll('.math[data-math]:not([data-rendered])')];
    if (boxes.length === 0) return Promise.resolve();
    const draw = () => {
        for (const box of boxes) {
            const display = box.classList.contains('math-display');
            const tex = box.textContent;
            const key = `${display ? 'D' : 'I'}${mathml ? 'M' : 'H'}${tex}`;
            let html = cache.get(key);
            if (html === undefined) {
                // trust: false (the default) keeps \href, \url and friends from making javascript: links
                html = DOMPurify.sanitize(
                    katex.renderToString(tex, {
                        displayMode: display,
                        throwOnError: false,
                        output: mathml ? 'mathml' : 'html',
                    }),
                    { USE_PROFILES: { html: true, mathMl: true } },
                );
                cache.set(key, html);
                if (cache.size > 500) cache.delete(cache.keys().next().value);
            }
            box.innerHTML = html;
            box.dataset.rendered = '';
        }
    };
    if (katex) return Promise.resolve(draw());
    katexLoad ??= import('katex').then((m) => (katex = m.default));
    return katexLoad.then(draw);
}
