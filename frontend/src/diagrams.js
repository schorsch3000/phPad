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

// Series colors for pie, bar and line charts, in a fixed order: eight hues checked for colorblind
// separation and contrast, each stepped for its background (light: white, dark: phPad's #18181b).
// Mermaid's own are pastels, and a line in its first color was barely visible.
const SERIES = {
    light: ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'],
    dark: ['#3987e5', '#d95926', '#199e70', '#c98500', '#d55181', '#008300', '#9085e9', '#e66767'],
};

/** phPad's colors for drawings: the page's background, text and lines, the accent for shapes. */
const COLORS = {
    dark: {
        bg: '#18181b',
        text: '#fafafa',
        muted: '#a1a1aa',
        box: '#2b2d4a',
        border: '#b0b3d6',
        alt: '#27272a',
        note: '#3f3a1e',
    },
    light: {
        bg: '#ffffff',
        text: '#18181b',
        muted: '#52525b',
        box: '#ecedf7',
        border: '#474a8a',
        alt: '#f4f4f5',
        note: '#fef9c3',
    },
};

/** Mermaid's "base" theme in phPad's colors. */
function themeVariables(isDark) {
    const c = COLORS[isDark ? 'dark' : 'light'];
    const series = SERIES[isDark ? 'dark' : 'light'];
    return {
        darkMode: isDark,
        background: c.bg,
        fontFamily: 'Fira Sans, system-ui, sans-serif',
        primaryColor: c.box,
        primaryBorderColor: c.border,
        primaryTextColor: c.text,
        secondaryColor: c.alt,
        tertiaryColor: c.alt,
        lineColor: c.muted,
        textColor: c.text,
        noteBkgColor: c.note,
        noteTextColor: c.text,
        ...Object.fromEntries(series.map((color, i) => [`pie${i + 1}`, color])),
        pieTitleTextColor: c.text,
        pieLegendTextColor: c.text,
        pieSectionTextColor: '#18181b', // dark ink reads on all eight hues
        pieStrokeColor: c.bg, // a thin gap between the slices
        pieStrokeWidth: '2px',
        pieOuterStrokeWidth: '0px',
        pieOpacity: '1', // Mermaid's 0.7 made the slices paler than their legend
        xyChart: {
            backgroundColor: c.bg,
            titleColor: c.text,
            xAxisLabelColor: c.muted,
            xAxisTitleColor: c.text,
            xAxisTickColor: c.muted,
            xAxisLineColor: c.muted,
            yAxisLabelColor: c.muted,
            yAxisTitleColor: c.text,
            yAxisTickColor: c.muted,
            yAxisLineColor: c.muted,
            plotColorPalette: series.join(','),
        },
    };
}

async function renderMermaid(source, isDark) {
    mermaidLoad ??= import('mermaid').then((m) => m.default);
    const mermaid = await mermaidLoad;
    mermaid.initialize({
        startOnLoad: false,
        securityLevel: 'strict',
        theme: 'base',
        themeVariables: themeVariables(isDark),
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

async function renderGraphviz(source, isDark) {
    vizLoad ??= import('@viz-js/viz').then((m) => m.instance());
    const viz = await vizLoad;
    // defaults like Graphviz's -G/-N/-E options: what the diagram sets itself wins. Without them it is
    // black on white, also in dark mode
    const c = COLORS[isDark ? 'dark' : 'light'];
    const font = { fontname: 'Fira Sans', fontcolor: c.text };
    const result = viz.render(source, {
        format: 'svg',
        graphAttributes: { ...font, bgcolor: 'transparent', color: c.muted },
        nodeAttributes: { ...font, color: c.border, fillcolor: c.box, style: 'filled' },
        edgeAttributes: { ...font, color: c.muted },
    });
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
export function renderDiagrams(el, { isDark = dark() } = {}) {
    const done = [];
    for (const box of el.querySelectorAll('.diagram[data-diagram]:not([data-rendered])')) {
        const kind = box.dataset.diagram;
        const source = box.textContent;
        const key = `${kind}|${isDark ? 'dark' : 'light'}|${source}`;
        const cached = cache.get(key);
        if (cached) {
            show(box, cached);
            continue;
        }
        if (!pending.has(key)) {
            const drawing =
                kind === 'mermaid'
                    ? (mermaidQueue = mermaidQueue.then(() => renderMermaid(source, isDark)))
                    : renderGraphviz(source, isDark);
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
        // a box of a preview rebuilt meanwhile is simply not on the page any more
        done.push(pending.get(key).then((result) => show(box, result)));
    }
    return Promise.all(done);
}
