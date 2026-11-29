// Downloads of a pad: its Markdown, a standalone HTML file, and printing (which browsers also offer
// as "Save as PDF"). The HTML file must work offline and anywhere, so it carries its own small
// stylesheet, uploaded images as data: URLs, diagrams as inline SVG, and formulas as MathML (which
// browsers draw without KaTeX's CSS).

import { renderDiagrams } from './diagrams.js';
import { renderMarkdown } from './markdown.js';
import { renderMath } from './math.js';
import { titleSlug } from './titlehash.js';

/** The pad rendered for reading outside phPad: light colors, checkboxes display-only. */
async function renderStatic(text) {
    const el = document.createElement('div');
    el.className = 'markdown';
    el.innerHTML = renderMarkdown(text);
    for (const box of el.querySelectorAll('input.task-box')) box.setAttribute('disabled', '');
    // phPad's own bookkeeping (source lines for scrolling, checkbox positions) means nothing outside it
    for (const node of el.querySelectorAll('[data-line], [data-start]')) {
        for (const attr of ['data-line', 'data-start', 'data-end', 'data-index']) node.removeAttribute(attr);
    }
    await Promise.all([renderDiagrams(el, { isDark: false }), renderMath(el, { mathml: true })]);
    return el;
}

function save(name, type, content) {
    const url = URL.createObjectURL(new Blob([content], { type }));
    const a = Object.assign(document.createElement('a'), { href: url, download: name });
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
}

const fileName = (title) => titleSlug(title || '') || 'pad';

export function downloadMarkdown(title, text) {
    save(`${fileName(title)}.md`, 'text/markdown;charset=utf-8', text);
}

const escapeHtml = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/**
 * Puts the pad's uploaded images into the file as data: URLs, so it works offline. Images from other
 * sites stay links: the page may not fetch them (Content-Security-Policy, CORS), they need a connection.
 * An image that cannot be loaded (expired upload) stays as it is.
 */
async function inlineImages(el) {
    await Promise.all(
        [...el.querySelectorAll('img')].map(async (img) => {
            img.removeAttribute('loading');
            const src = img.getAttribute('src') || '';
            if (new URL(src, location.href).origin !== location.origin) return;
            try {
                const res = await fetch(src, { credentials: 'same-origin' });
                if (!res.ok) return;
                const blob = await res.blob();
                img.src = await new Promise((resolve, reject) => {
                    const reader = new FileReader();
                    reader.onload = () => resolve(reader.result);
                    reader.onerror = () => reject(reader.error);
                    reader.readAsDataURL(blob);
                });
            } catch {
                // keep the link
            }
        }),
    );
}

export async function downloadHtml(title, text) {
    const el = await renderStatic(text);
    await inlineImages(el);
    const html = `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="generator" content="phPad">
<title>${escapeHtml(title || 'Untitled')}</title>
<style>${EXPORT_CSS}</style>
</head>
<body>
<main class="markdown">
${el.innerHTML}
</main>
</body>
</html>
`;
    save(`${fileName(title)}.html`, 'text/html;charset=utf-8', html);
}

/** Prints the rendered pad on its own (the page's print stylesheet hides everything else). */
export async function printPad(text) {
    const root = await renderStatic(text);
    root.classList.add('print-root');
    document.body.append(root);
    const cleanup = () => root.remove();
    window.addEventListener('afterprint', cleanup, { once: true });
    window.print();
    setTimeout(cleanup, 60_000); // in case a browser never sends afterprint
}

// a compact light stylesheet for the downloaded HTML file: phPad's look, without its fonts and app styles
const EXPORT_CSS = `
:root { color-scheme: light; }
body { margin: 0; background: #fff; color: #18181b;
  font: 16px/1.6 system-ui, -apple-system, 'Segoe UI', sans-serif; }
main { max-width: 760px; margin: 0 auto; padding: 32px 16px 64px; }
h1, h2, h3, h4, h5, h6 { line-height: 1.25; margin: 1.6em 0 0.6em; }
h1 { font-size: 2em; margin-top: 0; } h2 { font-size: 1.5em; } h3 { font-size: 1.25em; }
p, ul, ol, dl, table, pre, blockquote, details, .diagram, .math-display { margin: 0 0 1em; }
a { color: #474a8a; }
img, svg { max-width: 100%; height: auto; }
code, pre { font-family: ui-monospace, 'Fira Code', Menlo, Consolas, monospace; font-size: 0.9em; }
:not(pre) > code { background: #f4f4f5; padding: 0.1em 0.3em; border-radius: 4px; }
pre { background: #f4f4f5; padding: 12px; border-radius: 6px; overflow-x: auto; }
pre.code-block { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 12px; }
pre.code-block.no-lines { grid-template-columns: minmax(0, 1fr); }
.code-lines { color: #a1a1aa; text-align: right; user-select: none; white-space: pre; }
blockquote { border-left: 3px solid #d4d4d8; padding-left: 12px; color: #3f3f46; }
table { border-collapse: collapse; }
th, td { border: 1px solid #e4e4e7; padding: 6px 10px; }
th { background: #fafafa; }
hr { border: 0; border-top: 1px solid #e4e4e7; margin: 2em 0; }
mark { background: #fef08a; }
.callout { border-left: 4px solid #474a8a; background: #f4f4f5; padding: 10px 14px; border-radius: 4px; margin: 0 0 1em; }
.callout-success { border-color: #15803d; } .callout-warning { border-color: #b45309; } .callout-danger { border-color: #b91c1c; }
.callout-title { font-weight: 600; margin: 0 0 4px; }
.callout > :last-child { margin-bottom: 0; }
details.spoiler { border: 1px solid #e4e4e7; border-radius: 6px; padding: 8px 12px; }
details.spoiler > summary { cursor: pointer; font-weight: 600; }
.diagram, .math-display { text-align: center; overflow-x: auto; }
.diagram-error pre, .diagram-source { text-align: left; white-space: pre-wrap; }
.diagram-error pre { color: #b91c1c; }
.footnotes { font-size: 0.9em; color: #3f3f46; }
.hljs-keyword, .hljs-selector-tag, .hljs-built_in { color: #7c3aed; }
.hljs-string, .hljs-attr { color: #15803d; }
.hljs-number, .hljs-literal { color: #b45309; }
.hljs-comment { color: #71717a; font-style: italic; }
.hljs-title, .hljs-function { color: #1d4ed8; }
`;
