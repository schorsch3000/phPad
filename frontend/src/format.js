// "Format": tidies the Markdown with Prettier (tables aligned, list markers and emphasis made uniform,
// blank lines around headings) and applies the result as a few small edits, not as one replacement of
// the whole text, so other people's cursors and their typing elsewhere in the pad stay where they are.
// Prettier is large (about 380 KB), so it loads on the first use only.

let prettier = null;
let prettierCss = null;

async function load() {
    prettier ??= Promise.all([import('prettier/standalone'), import('prettier/plugins/markdown')]);
    return prettier;
}

/** The text as Prettier formats it. Lines are not rewrapped, code blocks are left alone. */
export async function formatMarkdown(text) {
    const [standalone, markdown] = await load();
    return standalone.format(text, {
        parser: 'markdown',
        plugins: [markdown],
        proseWrap: 'preserve',
        embeddedLanguageFormatting: 'off',
    });
}

/**
 * The site style (views/style.js) as Prettier formats it, in the style of phPad's own CSS. Front matter
 * stays as it is. Throws on CSS that Prettier cannot read; the message names line and column.
 */
export async function formatCss(text) {
    prettierCss ??= Promise.all([import('prettier/standalone'), import('prettier/plugins/postcss')]);
    const [standalone, postcss] = await prettierCss;
    return standalone.format(text, {
        parser: 'css',
        plugins: [postcss],
        singleQuote: true,
        tabWidth: 4,
        printWidth: 120,
    });
}

/** Above this many lines × lines in the changed middle part, one replacement is used instead of a diff. */
const MAX_DIFF_CELLS = 4_000_000;

/**
 * The edits that turn $before into $after, as {from, remove, insert} with positions in $before, in
 * ascending order (apply them from the last to the first). A line diff, each changed block trimmed
 * further to the characters that really differ.
 */
export function textEdits(before, after) {
    if (before === after) return [];
    const a = before.split('\n');
    const b = after.split('\n');
    const { head, keep } = matchLines(a, b);

    // offsets of the line starts in $before
    const starts = [0];
    for (const line of a) starts.push(starts[starts.length - 1] + line.length + 1);

    const edits = [];
    let i = head;
    let j = head;
    for (const [ki, kj] of keep) {
        if (ki > i || kj > j) {
            // lines i..ki-1 of a become lines j..kj-1 of b; as text including their line breaks
            const from = starts[i];
            const inserted = kj > j ? b.slice(j, kj).join('\n') + (kj < b.length ? '\n' : '') : '';
            edits.push(trim(from, before.slice(from, starts[ki]), inserted));
        }
        i = ki + 1;
        j = kj + 1;
    }
    const result = edits.filter((e) => e.remove > 0 || e.insert !== '');
    // the line ends at the very end of the text are easy to get wrong: if the edits do not give exactly
    // $after, one replacement does
    return apply(before, result) === after ? result : [trim(0, before, after)];
}

/** $text with $edits applied (from the last to the first). */
export function apply(text, edits) {
    for (const e of [...edits].reverse()) text = text.slice(0, e.from) + e.insert + text.slice(e.from + e.remove);
    return text;
}

/**
 * The lines $a and $b have in common, as pairs [index in a, index in b] (longest common subsequence),
 * after the common head; the last pair is the start of the common tail. Above MAX_DIFF_CELLS for the
 * changed middle, that middle counts as completely changed.
 */
function matchLines(a, b) {
    let head = 0;
    while (head < a.length && head < b.length && a[head] === b[head]) head++;
    let tail = 0;
    while (tail < a.length - head && tail < b.length - head && a[a.length - 1 - tail] === b[b.length - 1 - tail])
        tail++;
    const n = a.length - head - tail;
    const m = b.length - head - tail;
    const keep = [];
    if (n > 0 && m > 0 && n * m <= MAX_DIFF_CELLS) {
        const lcs = new Uint32Array((n + 1) * (m + 1));
        for (let i = n - 1; i >= 0; i--)
            for (let j = m - 1; j >= 0; j--)
                lcs[i * (m + 1) + j] =
                    a[head + i] === b[head + j]
                        ? lcs[(i + 1) * (m + 1) + j + 1] + 1
                        : Math.max(lcs[(i + 1) * (m + 1) + j], lcs[i * (m + 1) + j + 1]);
        let i = 0;
        let j = 0;
        while (i < n && j < m) {
            if (a[head + i] === b[head + j]) keep.push([head + i++, head + j++]);
            else if (lcs[(i + 1) * (m + 1) + j] >= lcs[i * (m + 1) + j + 1]) i++;
            else j++;
        }
    }
    keep.push([a.length - tail, b.length - tail]); // the unchanged end closes the last block
    return { head, tail, keep };
}

/**
 * A line diff from $before to $after: [{type: 'same' | 'del' | 'add', text}], in order.
 */
export function diffLines(before, after) {
    const a = before.split('\n');
    const b = after.split('\n');
    const { head, tail, keep } = matchLines(a, b);
    const out = a.slice(0, head).map((text) => ({ type: 'same', text }));
    let i = head;
    let j = head;
    for (const [ki, kj] of keep) {
        while (i < ki) out.push({ type: 'del', text: a[i++] });
        while (j < kj) out.push({ type: 'add', text: b[j++] });
        if (ki < a.length - tail) out.push({ type: 'same', text: a[ki] });
        i = ki + 1;
        j = kj + 1;
    }
    for (const text of a.slice(a.length - tail)) out.push({ type: 'same', text });
    return out;
}

/** One replacement, reduced to the characters that differ. */
function trim(from, removed, inserted) {
    let start = 0;
    while (start < removed.length && start < inserted.length && removed[start] === inserted[start]) start++;
    let end = 0;
    while (
        end < removed.length - start &&
        end < inserted.length - start &&
        removed[removed.length - 1 - end] === inserted[inserted.length - 1 - end]
    )
        end++;
    return {
        from: from + start,
        remove: removed.length - start - end,
        insert: inserted.slice(start, inserted.length - end),
    };
}
