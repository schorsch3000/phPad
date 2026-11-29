// Diagrams from fenced code blocks: ```mermaid, and ```graphviz or ```dot (Graphviz's DOT language),
// as in HedgeDoc. markdown.js turns such a block into <div class="diagram" data-diagram="…"> with the
// source as text; renderDiagrams() replaces that with the drawing. Both libraries are large (Mermaid
// about 3 MB, Graphviz about 1.4 MB of WebAssembly), so each loads only when a pad uses it.
//
// The drawings come from other people's text, so the SVG goes through DOMPurify like everything else.
// Mermaid draws its labels as SVG text (htmlLabels off): HTML inside <foreignObject> would not survive
// the sanitizer.

import DOMPurify from 'dompurify';

export const DIAGRAM_LANGUAGES = { mermaid: 'mermaid', graphviz: 'graphviz', dot: 'graphviz' };

/** Rendered drawings by kind, color scheme and source: the preview is rebuilt on every keystroke. */
const cache = new Map();
const CACHE_SIZE = 50;

/** Drawings in progress, so a preview rebuilt meanwhile waits for the same one instead of starting another. */
const pending = new Map();

let mermaidLoad = null;
let mermaidQueue = Promise.resolve(); // Mermaid draws in a hidden element of the page: one at a time
let vizLoad = null;
let mermaidId = 0;

const dark = () => matchMedia('(prefers-color-scheme: dark)').matches;

async function renderMermaid(source) {
    mermaidLoad ??= import('mermaid').then((m) => m.default);
    const mermaid = await mermaidLoad;
    mermaid.initialize({
        startOnLoad: false,
        securityLevel: 'strict',
        theme: dark() ? 'dark' : 'default',
        htmlLabels: false,
        flowchart: { htmlLabels: false },
        fontFamily: 'Fira Sans, system-ui, sans-serif',
    });
    const id = `phpad-mermaid-${++mermaidId}`;
    try {
        const { svg } = await mermaid.render(id, source);
        return svg;
    } finally {
        document.getElementById(`d${id}`)?.remove(); // what a failed render leaves behind
    }
}

async function renderGraphviz(source) {
    vizLoad ??= import('@viz-js/viz').then((m) => m.instance());
    const viz = await vizLoad;
    const result = viz.render(source, { format: 'svg' });
    if (result.status !== 'success') {
        throw new Error(result.errors.map((e) => e.message).join('\n') || 'Graphviz could not draw this');
    }
    return result.output;
}

function sanitize(svg) {
    return DOMPurify.sanitize(svg, { USE_PROFILES: { svg: true, svgFilters: true } });
}

function show(box, result) {
    box.classList.toggle('diagram-error', 'error' in result);
    if ('error' in result) {
        box.replaceChildren(Object.assign(document.createElement('pre'), { textContent: result.error }));
    } else {
        box.innerHTML = result.svg;
    }
    box.dataset.rendered = '';
}

/** Draws every diagram placeholder in el. Cached drawings appear at once, others when ready. */
export function renderDiagrams(el) {
    for (const box of el.querySelectorAll('.diagram[data-diagram]:not([data-rendered])')) {
        const kind = box.dataset.diagram;
        const source = box.textContent;
        const key = `${kind}|${dark() ? 'dark' : 'light'}|${source}`;
        const cached = cache.get(key);
        if (cached) {
            show(box, cached);
            continue;
        }
        if (!pending.has(key)) {
            const drawing =
                kind === 'mermaid'
                    ? (mermaidQueue = mermaidQueue.then(() => renderMermaid(source)))
                    : renderGraphviz(source);
            pending.set(
                key,
                drawing
                    .then(
                        (svg) => ({ svg: sanitize(svg) }),
                        (err) => ({ error: `${kind === 'mermaid' ? 'Mermaid' : 'Graphviz'}: ${err?.message || err}` }),
                    )
                    .then((result) => {
                        pending.delete(key);
                        cache.set(key, result);
                        if (cache.size > CACHE_SIZE) cache.delete(cache.keys().next().value);
                        return result;
                    }),
            );
            if (kind === 'mermaid') mermaidQueue = mermaidQueue.catch(() => {}); // one failure must not block the rest
        }
        pending.get(key).then((result) => {
            if (box.isConnected) show(box, result); // the preview may have been rebuilt meanwhile
        });
    }
}
