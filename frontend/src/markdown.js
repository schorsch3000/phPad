// Markdown to sanitized HTML. Pads are written by other people, so their Markdown is effectively
// their HTML: everything goes through DOMPurify before it touches the page.

import MarkdownIt from 'markdown-it';
import DOMPurify from 'dompurify';

const md = new MarkdownIt({ html: true, linkify: true, typographer: true });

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
    return text.split(/^---[ \t]*$/m).map((s) => s.trim()).filter((s, i, all) => s !== '' || all.length === 1);
}

/** Puts sanitized HTML into el; images that fail to load (expired uploads) become a placeholder. */
export function renderInto(el, text) {
    el.innerHTML = renderMarkdown(text);
    for (const img of el.querySelectorAll('img')) {
        img.addEventListener('error', () => {
            const placeholder = document.createElement('span');
            placeholder.className = 'img-missing';
            placeholder.textContent = `Image not available${img.alt ? `: ${img.alt}` : ''}`;
            img.replaceWith(placeholder);
        }, { once: true });
    }
}
