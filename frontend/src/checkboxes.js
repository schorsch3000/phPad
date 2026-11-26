// Checkboxes from "[ ]" and "[x]" anywhere in the text: list items, table cells, mid-sentence.
// Code and links are left alone. Each box carries where it comes from in the source (the block's
// line range and its position among the boxes there), so a click can flip exactly that "[ ]" / "[x]".

/** "[ ]", "[x]" or "[X]", unless it is the start of a link ("[x](…)", "[x][ref]") or a definition ("[x]:"). */
const BOX = /\[([ xX])\](?![([:])/g;

/**
 * markdown-it plugin. Runs after inline parsing, on the text tokens only, so code spans, code blocks
 * and link texts never turn into checkboxes.
 */
export function checkboxes(md) {
    md.core.ruler.push('checkboxes', (state) => {
        const seenPerLine = new Map(); // boxes (and code-span matches) already counted per block start line
        let lastMap = null; // table cells have no line map of their own; their row (tr_open) has one
        state.tokens.forEach((block, i) => {
            if (block.map) lastMap = block.map;
            if (block.type !== 'inline' || !block.children || !lastMap) return;
            const [start, end] = lastMap;
            let index = seenPerLine.get(start) ?? 0;
            const children = [];
            for (const child of block.children) {
                if (child.type === 'code_inline') {
                    // the source scan in findBox() sees these too; count them to stay aligned, but don't render
                    index += [...child.content.matchAll(BOX)].length;
                    children.push(child);
                    continue;
                }
                if (child.type !== 'text' || child.content.search(BOX) === -1) {
                    children.push(child);
                    continue;
                }
                let last = 0;
                for (const m of child.content.matchAll(BOX)) {
                    if (m.index > last) children.push(text(state, child.content.slice(last, m.index)));
                    const box = new state.Token('html_inline', '', 0);
                    const checked = m[1] !== ' ' ? ' checked' : '';
                    box.content = `<input type="checkbox" class="task-box" data-start="${start}" data-end="${end}" data-index="${index}"${checked}>`;
                    children.push(box);
                    index++;
                    last = m.index + m[0].length;
                }
                if (last < child.content.length) children.push(text(state, child.content.slice(last)));
            }
            block.children = children;
            seenPerLine.set(start, index);

            // a list item that starts with a box gets the task-list look (no bullet)
            const first = children[0];
            if (first?.type === 'html_inline' && first.content.startsWith('<input type="checkbox" class="task-box"')) {
                const item = state.tokens[i - 2];
                if (item?.type === 'list_item_open') item.attrJoin('class', 'task-list-item');
            }
        });
    });
}

function text(state, content) {
    const token = new state.Token('text', '', 0);
    token.content = content;
    return token;
}

/**
 * Offset of the character inside the brackets of box number `index` within source lines [start, end),
 * or -1 if the text has changed so that it no longer exists.
 */
export function findBox(source, start, end, index) {
    let offset = 0;
    for (let line = 0; line < start; line++) {
        const next = source.indexOf('\n', offset);
        if (next === -1) return -1;
        offset = next + 1;
    }
    let stop = offset;
    for (let line = start; line < end; line++) {
        const next = source.indexOf('\n', stop);
        stop = next === -1 ? source.length : next + 1;
    }
    const matches = [...source.slice(offset, stop).matchAll(BOX)];
    return matches[index] ? offset + matches[index].index + 1 : -1;
}
