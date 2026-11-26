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
import { sourceLines } from './scrollsync.js';

const md = new MarkdownIt({
    html: true,
    linkify: true,
    typographer: true,
    // ```lang blocks with a known language are highlighted; others stay plain (markdown-it escapes them)
    highlight(code, lang) {
        const language = lang && hljs.getLanguage(lang) ? lang : null;
        if (!language) return '';
        try {
            return hljs.highlight(code, { language, ignoreIllegals: true }).value;
        } catch {
            return '';
        }
    },
});

// Extensions beyond CommonMark. Tables and ~~strikethrough~~ are built into markdown-it.
md.use(footnote) // text[^1] ... [^1]: note
    .use(mark) // ==marked==
    .use(sub) // H~2~O
    .use(sup) // x^2^
    .use(deflist) // term, then ": definition"
    .use(abbr) // *[HTML]: Hyper Text Markup Language
    .use(emoji) // :smile:
    .use(checkboxes) // [ ] and [x] anywhere, see checkboxes.js
    .use(sourceLines); // data-line on blocks, for coupled scrolling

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

/** Slides are separated by a line containing only "---". */
export function splitSlides(text) {
    return text
        .split(/^---[ \t]*$/m)
        .map((s) => s.trim())
        .filter((s, i, all) => s !== '' || all.length === 1);
}

/**
 * Puts sanitized HTML into el; images that fail to load (expired uploads) become a placeholder.
 * With onToggle, checkboxes can be clicked: onToggle(start, end, index, checked) gets the box's
 * position in the source (see checkboxes.js). Without it they are display-only.
 */
export function renderInto(el, text, { onToggle } = {}) {
    el.innerHTML = renderMarkdown(text);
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
