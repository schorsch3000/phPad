// Markdown to sanitized HTML. Pads are written by other people, so their Markdown is effectively
// their HTML: everything goes through DOMPurify before it touches the page.

import MarkdownIt from 'markdown-it';
import DOMPurify from 'dompurify';
import hljs from 'highlight.js/lib/common'; // ~35 common languages; colors come from style.css
import abbr from 'markdown-it-abbr';
import container from 'markdown-it-container';
import deflist from 'markdown-it-deflist';
import { full as emoji } from 'markdown-it-emoji';
import footnote from 'markdown-it-footnote';
import mark from 'markdown-it-mark';
import sub from 'markdown-it-sub';
import sup from 'markdown-it-sup';
import { checkboxes } from './checkboxes.js';
import { linkEnds } from './linkends.js';
import { DIAGRAM_LANGUAGES, renderDiagrams } from './diagrams.js';
import { math, mathFence, renderMath } from './math.js';
import 'katex/dist/katex.min.css'; // fonts load only when a formula needs them
import { h, icon } from './dom.js';
import { sourceLines } from './scrollsync.js';
import { toc } from './toc.js';

const md = new MarkdownIt({ html: true, linkify: true, typographer: true });

/**
 * "bash=100" -> {lang: 'bash', start: 100}; "bash" and "bash=" start at 1 (HedgeDoc syntax);
 * "bash=0" -> start null: no line numbers.
 */
export function parseFenceInfo(info) {
    const m = /^([^\s=]*)(?:=(\d*))?/.exec(info.trim());
    if (!m[2]) return { lang: m[1], start: 1 };
    const start = Math.min(Number(m[2]), 1e9);
    return { lang: m[1], start: start === 0 ? null : start };
}

// Code blocks: highlighted (when the language is known) with a line number column beside the code.
// The numbers are a separate column instead of being woven into the lines, so highlighting that
// spans several lines (block comments, multi-line strings) stays intact.
md.renderer.rules.fence = (tokens, idx, _options, _env, slf) => {
    const token = tokens[idx];
    const { lang, start } = parseFenceInfo(token.info);
    const code = token.content;
    if (lang === 'math') return mathFence(code, slf.renderAttrs(token));
    if (Object.hasOwn(DIAGRAM_LANGUAGES, lang)) {
        // drawn after rendering (diagrams.js); until then, and without JavaScript, the source shows
        return `<div class="diagram" data-diagram="${DIAGRAM_LANGUAGES[lang]}"${slf.renderAttrs(token)}><pre class="diagram-source">${md.utils.escapeHtml(code)}</pre></div>\n`;
    }
    let html = md.utils.escapeHtml(code);
    if (lang && hljs.getLanguage(lang)) {
        try {
            html = hljs.highlight(code, { language: lang, ignoreIllegals: true }).value;
        } catch {
            // keep the escaped plain text
        }
    }
    const langClass = lang ? ` class="language-${md.utils.escapeHtml(lang)}"` : '';
    if (start === null) {
        return `<pre class="code-block no-lines"${slf.renderAttrs(token)}><code${langClass}>${html}</code></pre>\n`;
    }
    const lines = code.replace(/\n$/, '').split('\n').length;
    const numbers = Array.from({ length: lines }, (_, i) => start + i).join('\n');
    return `<pre class="code-block"${slf.renderAttrs(token)}><span class="code-lines" aria-hidden="true">${numbers}</span><code${langClass}>${html}</code></pre>\n`;
};

// Extensions beyond CommonMark. Tables and ~~strikethrough~~ are built into markdown-it.
md.use(footnote) // text[^1] ... [^1]: note
    .use(mark) // ==marked==
    .use(sub) // H~2~O
    .use(sup) // x^2^
    .use(deflist) // term, then ": definition"
    .use(abbr) // *[HTML]: Hyper Text Markup Language
    .use(emoji) // :smile:
    .use(math) // $inline$ and $$display$$, see math.js
    .use(checkboxes) // [ ] and [x] anywhere, see checkboxes.js
    .use(sourceLines) // data-line on blocks, for coupled scrolling
    .use(toc) // heading anchors, and [TOC] on a line of its own
    .use(linkEnds); // a bare URL ends before a trailing ~ or _, as on GitHub

// :::info / :::success / :::warning / :::danger boxes, optionally with a title after the name
for (const kind of ['info', 'success', 'warning', 'danger']) {
    md.use(container, kind, {
        render(tokens, idx) {
            const token = tokens[idx];
            if (token.nesting !== 1) return '</div>\n';
            const title = token.info.trim().slice(kind.length).trim();
            return `<div class="callout callout-${kind}">${title ? `<p class="callout-title">${md.utils.escapeHtml(title)}</p>` : ''}\n`;
        },
    });
}

// :::spoiler Title ... ::: (HedgeDoc): a collapsed block that opens on click
md.use(container, 'spoiler', {
    render(tokens, idx) {
        const token = tokens[idx];
        if (token.nesting !== 1) return '</details>\n';
        const title = token.info.trim().slice('spoiler'.length).trim() || 'Spoiler';
        return `<details class="spoiler"><summary>${md.utils.escapeHtml(title)}</summary>\n`;
    },
});

DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A' && /^https?:/i.test(node.getAttribute('href') || '')) {
        node.setAttribute('target', '_blank');
        node.setAttribute('rel', 'noopener noreferrer');
    }
    if (node.tagName === 'IMG') node.setAttribute('loading', 'lazy');
});

export function renderMarkdown(text) {
    return DOMPurify.sanitize(md.render(text), { USE_PROFILES: { html: true }, FORBID_TAGS: ['style', 'form'] });
}

/**
 * Slides are separated by a line containing only "---", or "----" (HedgeDoc's vertical slides, which
 * phPad shows in the same row: one after the other).
 */
export function splitSlides(text) {
    return text
        .split(/^-{3,4}[ \t]*$/m)
        .map((s) => s.trim())
        .filter((s, i, all) => s !== '' || all.length === 1);
}

/**
 * A slide's speaker notes: everything from a line starting with "Note:" (as in HedgeDoc and reveal.js).
 * Only the speaker view shows them.
 */
export function slideNotes(slide) {
    const m = /^[ \t]*notes?:[ \t]?/im.exec(slide);
    if (!m) return { body: slide, notes: '' };
    return { body: slide.slice(0, m.index).trim(), notes: slide.slice(m.index + m[0].length).trim() };
}

/**
 * Puts sanitized HTML into el; images that fail to load (expired uploads) become a placeholder.
 * With onToggle, checkboxes can be clicked: onToggle(start, end, index, checked) gets the box's
 * position in the source (see checkboxes.js). Without it they are display-only.
 * With copyButtons, code blocks get a button that copies their code (not in presentations).
 */
export function renderInto(el, text, { onToggle, copyButtons = false } = {}) {
    // the preview is rebuilt on every keystroke (anyone's): opened spoilers and <details> stay open
    const open = [...el.querySelectorAll('details')].map((d) => d.open);
    el.innerHTML = renderMarkdown(text);
    el.querySelectorAll('details').forEach((d, i) => open[i] && (d.open = true));
    renderDiagrams(el);
    renderMath(el);
    if (copyButtons) {
        for (const pre of el.querySelectorAll('pre.code-block')) pre.append(copyButton(pre.querySelector('code')));
    }
    for (const box of el.querySelectorAll('input.task-box')) {
        if (!onToggle) {
            box.disabled = true;
            continue;
        }
        box.addEventListener('change', () =>
            onToggle(Number(box.dataset.start), Number(box.dataset.end), Number(box.dataset.index), box.checked),
        );
    }
    for (const img of el.querySelectorAll('img')) {
        img.addEventListener(
            'error',
            () => {
                const placeholder = document.createElement('span');
                placeholder.className = 'img-missing';
                placeholder.textContent = `Image not available${img.alt ? `: ${img.alt}` : ''}`;
                img.replaceWith(placeholder);
            },
            { once: true },
        );
    }
}

function copyButton(code) {
    const button = h(
        'button',
        { type: 'button', class: 'icon-btn copy-btn', 'aria-label': 'Copy code', title: 'Copy code' },
        icon('copy', 14),
    );
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(code.textContent);
            button.replaceChildren(icon('check', 14));
            button.setAttribute('aria-label', 'Copied');
            setTimeout(() => {
                button.replaceChildren(icon('copy', 14));
                button.setAttribute('aria-label', 'Copy code');
            }, 1500);
        } catch {
            // clipboard unavailable (insecure context, permission denied): select the code instead
            getSelection()?.selectAllChildren(code);
        }
    });
    return button;
}
