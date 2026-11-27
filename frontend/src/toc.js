// Heading anchors and [TOC]. Every heading gets id="h-<slug>" (the prefix keeps ids from clashing
// with names the page already uses), and a paragraph that is only "[TOC]" (HedgeDoc syntax)
// becomes a nested list of links to all headings.

/** "Hello, World!" -> "hello-world"; letters of any script are kept. */
function slugify(text) {
    return (
        text
            .toLowerCase()
            .trim()
            .replace(/[^\p{L}\p{N}\s-]/gu, '')
            .replace(/\s+/g, '-')
            .replace(/-+/g, '-')
            .replace(/^-|-$/g, '') || 'section'
    );
}

/** Plain text of an inline token, as shown (code spans included, markup left out). */
function inlineText(token) {
    return (token.children || [])
        .filter((child) => child.type === 'text' || child.type === 'code_inline')
        .map((child) => child.content)
        .join('');
}

export function toc(md) {
    md.core.ruler.push('toc', (state) => {
        const tokens = state.tokens;

        // anchors for all headings, unique within the document
        const headings = [];
        const used = new Map();
        for (let i = 0; i < tokens.length; i++) {
            if (tokens[i].type !== 'heading_open') continue;
            const text = inlineText(tokens[i + 1]);
            const base = slugify(text);
            const count = (used.get(base) ?? 0) + 1;
            used.set(base, count);
            const id = `h-${count === 1 ? base : `${base}-${count}`}`;
            tokens[i].attrSet('id', id);
            headings.push({ level: Number(tokens[i].tag.slice(1)), text, id });
        }

        // [TOC] paragraphs
        for (let i = tokens.length - 3; i >= 0; i--) {
            if (
                tokens[i].type === 'paragraph_open' &&
                tokens[i + 1].type === 'inline' &&
                tokens[i + 1].content.trim().toUpperCase() === '[TOC]' &&
                tokens[i + 2].type === 'paragraph_close'
            ) {
                const block = new state.Token('html_block', '', 0);
                block.content = render(headings, md.utils.escapeHtml);
                block.map = tokens[i].map;
                tokens.splice(i, 3, block);
            }
        }
    });
}

/** Nested lists following the heading levels; a jump of more than one level still nests only once. */
function render(headings, escape) {
    if (headings.length === 0) return '<nav class="toc" aria-label="Contents"><p>No headings yet.</p></nav>\n';
    let html = '<nav class="toc" aria-label="Contents">';
    const stack = [];
    for (const h of headings) {
        while (stack.length && stack[stack.length - 1] > h.level) {
            html += '</li></ul>';
            stack.pop();
        }
        if (stack.length && stack[stack.length - 1] === h.level) {
            html += '</li>';
        } else {
            html += '<ul>';
            stack.push(h.level);
        }
        html += `<li><a href="#${h.id}">${escape(h.text)}</a>`;
    }
    html += '</li></ul>'.repeat(stack.length);
    return html + '</nav>\n';
}
