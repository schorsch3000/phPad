import {
    createPad,
    editorText,
    expect,
    login,
    newUser,
    resetConfig,
    test,
    typeInEditor,
    writeConfig,
} from './helpers.js';

test.beforeEach(resetConfig);

test('two people edit the same pad and see each other live, with named cursors', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');

    const path = await createPad(alice.page);
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toBeVisible();

    await typeInEditor(alice.page, '# Meeting notes\n\nfrom Alice');
    await expect(editorText(bob.page)).toContainText('from Alice');
    await expect(bob.page.locator('.preview-pane h1')).toHaveText('Meeting notes');
    await expect(bob.page.locator('.pad-title')).toHaveText('Meeting notes');

    await typeInEditor(bob.page, '\nand Bob');
    await expect(editorText(alice.page)).toContainText('and Bob');

    // Alice sees Bob's cursor with his name
    await expect(alice.page.locator('.cm-ySelectionInfo', { hasText: 'Bob' })).toBeAttached();
    await expect(alice.page.locator('.pad-foot')).toContainText('2 online');

    // a reload loads everything from the server
    await bob.page.reload();
    await expect(editorText(bob.page)).toContainText('from Alice');
    await expect(editorText(bob.page)).toContainText('and Bob');

    // the start page remembers the pad
    await bob.page.goto('/');
    await expect(bob.page.locator('.recent')).toContainText('Meeting notes');
});

test('a history version can be restored, and everyone sees the restore', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await bob.page.goto(path);

    await typeInEditor(alice.page, '# Version one');
    await expect(editorText(bob.page)).toContainText('Version one');
    await alice.page.evaluate(() => window.phpadSync.checkpoint('auto'));

    await alice.page.keyboard.press('ControlOrMeta+a');
    await alice.page.keyboard.type('# Version two');
    await expect(editorText(bob.page)).toContainText('Version two');

    await alice.page.getByRole('button', { name: 'History' }).click();
    await alice.page.locator('.history-item', { hasText: 'Version one' }).click();
    await expect(alice.page.locator('.history-preview h1')).toHaveText('Version one');
    // what changed since that version
    await alice.page.getByRole('button', { name: 'Changes since' }).click();
    await expect(alice.page.locator('.history-diff .diff-del')).toHaveText('−# Version one');
    await expect(alice.page.locator('.history-diff .diff-add')).toHaveText('+# Version two');
    await expect(alice.page.locator('.history-preview')).toBeHidden();
    await alice.page.getByRole('button', { name: 'Version', exact: true }).click();
    await expect(alice.page.locator('.history-preview h1')).toHaveText('Version one');
    await alice.page.getByRole('button', { name: 'Restore this version' }).click();

    await expect(editorText(bob.page)).toContainText('Version one');
    await expect(editorText(bob.page)).not.toContainText('Version two');
    await expect(alice.page.locator('.history-item', { hasText: 'Restored' })).toBeVisible();
});

test('images can be uploaded and appear in the preview', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    await editorText(alice.page).click();

    // 1x1 red PNG
    const png = Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
        'base64',
    );
    await alice.page.locator('input[type=file]').setInputFiles({ name: 'dot.png', mimeType: 'image/png', buffer: png });

    await expect(editorText(alice.page)).toContainText('![dot](/img/');
    const img = alice.page.locator('.preview-pane img');
    await expect(img).toBeVisible();
    expect(await img.evaluate((el) => el.naturalWidth)).toBe(1);
});

test('uploads can be switched off', async ({ browser }) => {
    writeConfig({ uploads: { mode: 'off' } });
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    const path = await createPad(alice.page);
    await expect(alice.page.getByRole('button', { name: 'Upload image' })).toHaveCount(0);

    const status = await alice.page.evaluate(async (p) => {
        const me = await (await fetch('/api/me')).json();
        const form = new FormData();
        form.append('image', new Blob(['x'], { type: 'image/png' }), 'x.png');
        const res = await fetch(`/api${p.replace('/p/', '/pads/')}/uploads`, {
            method: 'POST',
            body: form,
            headers: { 'X-CSRF-Token': me.csrf },
        });
        return res.status;
    }, path);
    expect(status).toBe(403);
});

test('code blocks are syntax highlighted in the preview and in the editor', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    await alice.page.evaluate(() => window.phpadSync.text.insert(0, '```js\n// a comment\nconst answer = 42;\n```\n'));

    const preview = alice.page.locator('.preview-pane pre code');
    await expect(preview.locator('.hljs-keyword')).toHaveText('const');
    await expect(preview.locator('.hljs-number')).toHaveText('42');
    await expect(preview.locator('.hljs-comment')).toHaveText('// a comment');

    // in the editor, "const" gets the keyword color once the JavaScript parser has loaded
    const keyword = alice.page.locator('.cm-line span', { hasText: /^const$/ });
    await expect(keyword).toHaveCount(1);
    const colors = await alice.page.evaluate(() => {
        const span = [...document.querySelectorAll('.cm-line span')].find((s) => s.textContent === 'const');
        return { token: getComputedStyle(span).color, line: getComputedStyle(span.closest('.cm-line')).color };
    });
    expect(colors.token).not.toBe(colors.line);
});

test('remote typing is replayed keystroke by keystroke, not in jumps', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toBeVisible();

    // Bob records when each change becomes visible
    await bob.page.evaluate(() => {
        window.changeTimes = [];
        window.phpadSync.text.observe(() => window.changeTimes.push(performance.now()));
    });
    await editorText(alice.page).click();
    await alice.page.keyboard.type('abcdefghij', { delay: 30 }); // several keystrokes per batch

    await expect(editorText(bob.page)).toContainText('abcdefghij');
    const times = await bob.page.evaluate(() => window.changeTimes);
    const gaps = times.slice(1).map((t, i) => t - times[i]);
    // applied in batches, most changes would land within the same few ms;
    // replayed, they keep roughly the 30 ms rhythm they were typed with
    expect(gaps.filter((g) => g >= 15).length).toBeGreaterThanOrEqual(7);
});

test('extended Markdown renders: tables, task lists, footnotes, callouts, spoilers and more', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    const text = [
        '| Name | Qty |',
        '|------|----:|',
        '| Tea  |   2 |',
        '',
        '- [x] done',
        '- [ ] open',
        '',
        'Water is H~2~O, area is m^2^, this is ==marked== and ~~gone~~ :smile:',
        '',
        'With a note[^1].',
        '',
        '[^1]: The footnote.',
        '',
        'Term',
        ': Definition',
        '',
        '*[HTML]: Hyper Text Markup Language',
        'Some HTML here.',
        '',
        ':::warning Careful',
        'Inside the box.',
        ':::',
        '',
        ':::spoiler Solution',
        'Hidden answer.',
        ':::',
        '',
        '<script>window.hacked = true</script><img src=x onerror="window.hacked = true">',
    ].join('\n');
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), text);

    const p = alice.page.locator('.preview-pane');
    await expect(p.locator('table td').first()).toHaveText('Tea');
    await expect(p.locator('input.task-box')).toHaveCount(2);
    await expect(p.locator('input.task-box').first()).toBeChecked();
    await expect(p.locator('sub')).toHaveText('2');
    await expect(p.locator('sup', { hasText: '2' })).toBeVisible();
    await expect(p.locator('mark')).toHaveText('marked');
    await expect(p.locator('s')).toHaveText('gone');
    await expect(p).toContainText('😄');
    await expect(p.locator('dl dt')).toHaveText('Term');
    await expect(p.locator('abbr[title="Hyper Text Markup Language"]').first()).toHaveText('HTML');
    await expect(p.locator('.callout-warning .callout-title')).toHaveText('Careful');
    await expect(p.locator('.footnotes')).toContainText('The footnote.');
    await expect(p.locator('details.spoiler summary')).toHaveText('Solution');
    await expect(p.getByText('Hidden answer.')).toBeHidden();
    await p.locator('details.spoiler summary').click();
    await expect(p.getByText('Hidden answer.')).toBeVisible();
    // it stays open while the text changes
    await alice.page.evaluate(() => window.phpadSync.text.insert(0, 'x'));
    await expect(p.locator('details.spoiler')).toHaveAttribute('open', '');
    expect(await alice.page.evaluate(() => window.hacked)).toBeUndefined();

    // jumping to the footnote is an in-page link: it must not rebuild the pad view
    await alice.page.evaluate(() => (document.querySelector('.cm-editor').dataset.marker = 'same'));
    await p.locator('.footnote-ref a').click();
    await expect(alice.page).toHaveURL(/#fn1$/);
    await expect(alice.page.locator('.cm-editor[data-marker="same"]')).toHaveCount(1);
});

test('code colors: Dracula by default, configurable on the server, and each person can choose their own', async ({
    browser,
}) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    const path = await createPad(alice.page);
    await alice.page.evaluate(() => window.phpadSync.text.insert(0, '```js\nconst a = 1;\n```\n'));
    await expect(alice.page.locator('.status')).toContainText('Synced'); // stored before the reload below
    const keyword = alice.page.locator('.preview-pane .hljs-keyword');
    const theme = () => alice.page.evaluate(() => document.documentElement.dataset.codeTheme);
    const keywordColor = () => keyword.evaluate((el) => getComputedStyle(el).color);

    expect(await theme()).toBe('dracula');
    const draculaColor = await keywordColor();

    // the server default changes everybody who has not chosen their own
    writeConfig({ code_theme: 'nord' });
    await alice.page.reload();
    expect(await theme()).toBe('nord');
    await expect(alice.page.getByLabel('Code colors')).toHaveValue('');
    expect(await keywordColor()).not.toBe(draculaColor);

    // an own choice applies at once, and wins over the server default, also after a reload
    await alice.page.getByLabel('Code colors').selectOption('github');
    expect(await theme()).toBe('github');
    await alice.page.goto(path);
    expect(await theme()).toBe('github');

    // back to the server default
    await alice.page.getByLabel('Code colors').selectOption('');
    expect(await theme()).toBe('nord');
});

test('[ ] and [x] become clickable checkboxes anywhere; clicking flips them in the text for everyone', async ({
    browser,
}) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    const text = [
        '- [ ] list item',
        '- [x] done item',
        '',
        '| Task | Done |',
        '|------|------|',
        '| Tea  | [ ]  |',
        '| Cake | [x]  |',
        '',
        'Mid-sentence [ ] box, `[ ] in code`, and a [x](https://example.com) link.',
        '',
        '```',
        '[ ] in a code block',
        '```',
        '',
        'Second [ ] in a paragraph with [ ] two.',
    ].join('\n');
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), text);
    await bob.page.goto(path);

    const boxes = alice.page.locator('.preview-pane input.task-box');
    // 2 list + 2 table + 1 mid-sentence + 2 in the last paragraph; none from code or the link
    await expect(boxes).toHaveCount(7);
    await expect(alice.page.locator('.preview-pane li.task-list-item')).toHaveCount(2);
    await expect(alice.page.locator('.preview-pane a[href="https://example.com"]')).toHaveText('x');
    await expect(alice.page.locator('.preview-pane code').first()).toHaveText('[ ] in code');

    const source = () => bob.page.evaluate(() => window.phpadSync.text.toString());

    // table cell "Tea": [ ] -> [x], seen by Bob
    await alice.page.locator('.preview-pane td input.task-box').first().check();
    await expect.poll(source).toContain('| Tea  | [x]  |');
    // mid-sentence box; the one in inline code must stay untouched
    await alice.page.locator('.preview-pane p', { hasText: 'Mid-sentence' }).locator('input.task-box').check();
    await expect.poll(source).toContain('Mid-sentence [x] box, `[ ] in code`');
    // the second box of a paragraph with two
    await alice.page.locator('.preview-pane p', { hasText: 'Second' }).locator('input.task-box').nth(1).check();
    await expect.poll(source).toContain('Second [ ] in a paragraph with [x] two.');
    // unchecking a list item
    await alice.page.locator('.preview-pane li', { hasText: 'done item' }).locator('input.task-box').uncheck();
    await expect.poll(source).toContain('- [ ] done item');
    expect(await source()).toContain('[ ] in a code block');

    // people who may only read see the boxes, but cannot click them
    const reader = await newUser(browser, 'Reader');
    await reader.page.goto(path);
    await expect(reader.page.locator('.preview-pane input.task-box').first()).toBeDisabled();
});

test('in split view, editor and preview scroll together in both directions', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    // 80 sections of different heights, with code blocks and lists in between
    const sections = Array.from({ length: 80 }, (_, i) =>
        [
            `## Section ${i}`,
            '',
            'Some text. '.repeat(1 + (i % 5) * 8),
            '',
            i % 3 === 0 ? '```js\nconst a = 1;\nconst b = 2;\n```' : '- one\n- two',
            '',
        ].join('\n'),
    );
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), sections.join('\n'));
    await expect(alice.page.locator('.preview-pane h2')).toHaveCount(80);

    const editor = alice.page.locator('.cm-scroller');
    const preview = alice.page.locator('.preview-pane');
    /** The section heading closest to the top edge of the preview, and of the editor. */
    const previewTop = () =>
        preview.evaluate((pane) => {
            const top = pane.getBoundingClientRect().top;
            const headings = [...pane.querySelectorAll('h2')];
            const best = headings.reduce((a, b) =>
                Math.abs(b.getBoundingClientRect().top - top) < Math.abs(a.getBoundingClientRect().top - top) ? b : a,
            );
            return Number(best.textContent.replace('Section ', ''));
        });
    const editorTop = () =>
        editor.evaluate((scroller) => {
            const top = scroller.getBoundingClientRect().top;
            const lines = [...scroller.querySelectorAll('.cm-line')].filter((l) =>
                /^## Section \d+/.test(l.textContent),
            );
            const best = lines.reduce((a, b) =>
                Math.abs(b.getBoundingClientRect().top - top) < Math.abs(a.getBoundingClientRect().top - top) ? b : a,
            );
            return Number(best.textContent.replace('## Section ', ''));
        });

    // scroll the editor: the preview follows to the same section
    await editor.hover();
    await alice.page.mouse.wheel(0, 6000);
    await expect.poll(editorTop).toBeGreaterThan(10);
    await expect.poll(async () => Math.abs((await previewTop()) - (await editorTop()))).toBeLessThanOrEqual(1);

    // scroll the preview: now the editor follows
    await preview.hover();
    await alice.page.mouse.wheel(0, 5000);
    await expect.poll(async () => Math.abs((await previewTop()) - (await editorTop()))).toBeLessThanOrEqual(1);
    expect(await previewTop()).toBeGreaterThan(20);
});

test('code blocks have line numbers (start settable with ```lang=N) and a copy button', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await alice.context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await login(alice.page, 'user');
    await createPad(alice.page);
    const text = [
        '```bash=100',
        '# this should be line 100',
        'echo "hello"',
        '/* not a comment in bash */',
        '```',
        '',
        '```js',
        '/* a comment',
        '   over two lines */',
        'const a = 1;',
        '```',
        '',
        '```=7',
        'plain text',
        '```',
        '',
        '---',
        '',
        '```python=3',
        'print(1)',
        '```',
        '',
        '```bash=0',
        'echo no numbers',
        '```',
    ].join('\n');
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), text);

    const blocks = alice.page.locator('.preview-pane pre.code-block');
    await expect(blocks).toHaveCount(5);
    await expect(blocks.nth(0).locator('.code-lines')).toHaveText('100\n101\n102');
    await expect(blocks.nth(1).locator('.code-lines')).toHaveText('1\n2\n3');
    await expect(blocks.nth(2).locator('.code-lines')).toHaveText('7');
    // =0 switches line numbers off
    await expect(alice.page.locator('.preview-pane pre.code-block.no-lines')).toHaveText('echo no numbers');
    await expect(alice.page.locator('.preview-pane pre.code-block.no-lines .code-lines')).toHaveCount(0);
    // a comment spanning two lines stays one highlighted element
    await expect(blocks.nth(1).locator('.hljs-comment')).toHaveText('/* a comment\n   over two lines */');

    // copying gives the code without line numbers
    await blocks.nth(0).hover();
    await blocks.nth(0).getByRole('button', { name: 'Copy code' }).click();
    expect(await alice.page.evaluate(() => navigator.clipboard.readText())).toBe(
        '# this should be line 100\necho "hello"\n/* not a comment in bash */\n',
    );

    // the editor still highlights ```bash=100 as bash: the comment gets a color of its own
    const colors = await alice.page.evaluate(() => {
        const line = [...document.querySelectorAll('.cm-line')].find((l) => l.textContent.startsWith('# this should'));
        const span = line.querySelector('span');
        return { span: span && getComputedStyle(span).color, line: getComputedStyle(line).color };
    });
    expect(colors.span).not.toBeNull();
    expect(colors.span).not.toBe(colors.line);

    // in the presentation: line numbers, but no copy button
    await alice.page.getByRole('button', { name: 'Present', exact: true }).click();
    await expect(alice.page.locator('.slide pre.code-block').first().locator('.code-lines')).toHaveText(
        '100\n101\n102',
    );
    await expect(alice.page.locator('.slide .copy-btn')).toHaveCount(0);
});

/** Pastes a 1x1 PNG into the editor, offered either as clipboardData.files or only as an item (Firefox screenshots). */
async function pasteImage(page, { onlyAsItem }) {
    await page.locator('.cm-content').click();
    await page.evaluate((onlyAsItem) => {
        const png = Uint8Array.from(
            atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg=='),
            (c) => c.charCodeAt(0),
        );
        const file = new File([png], 'image.png', { type: 'image/png' });
        let data = new DataTransfer();
        data.items.add(file);
        if (onlyAsItem) {
            data = {
                files: [],
                items: [{ kind: 'file', type: 'image/png', getAsFile: () => file }],
                types: ['Files'],
                getData: () => '',
            };
        }
        const event = new ClipboardEvent('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', { value: data });
        document.querySelector('.cm-content').dispatchEvent(event);
    }, onlyAsItem);
}

test('pasting an image uploads it, also when the browser offers it only as a clipboard item', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);

    await pasteImage(alice.page, { onlyAsItem: false });
    await expect(alice.page.locator('.preview-pane img')).toHaveCount(1);
    await pasteImage(alice.page, { onlyAsItem: true });
    await expect(alice.page.locator('.preview-pane img')).toHaveCount(2);
});

test('pasting an image when uploads are off explains why nothing happens', async ({ browser }) => {
    writeConfig({ uploads: { mode: 'off' } });
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);

    await pasteImage(alice.page, { onlyAsItem: false });
    await expect(alice.page.getByRole('status')).toContainText('Image uploads are switched off');
    expect(await alice.page.evaluate(() => window.phpadSync.text.toString())).not.toContain('/img/');
});

test('the Markdown guide shows every feature, read-only, linked from the start page and every pad', async ({
    browser,
}) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await alice.page.goto('/');
    await alice.page.getByRole('link', { name: 'Markdown guide' }).click();
    await expect(alice.page).toHaveURL(/\/help$/);
    await expect(alice.page.locator('.pad-title')).toHaveText('Markdown guide');

    const p = alice.page.locator('.preview-pane');
    await expect(p.locator('h1')).toHaveText('Markdown guide');
    await expect(p.locator('table').first()).toBeVisible();
    await expect(p.locator('input.task-box').first()).toBeDisabled();
    await expect(p.locator('pre.code-block')).toHaveCount(4);
    await expect(p.locator('nav.toc a').first()).toHaveText('Markdown guide');
    await expect(p.locator('pre.code-block').nth(1).locator('.code-lines')).toHaveText('100\n101');
    await expect(p.locator('.callout')).toHaveCount(4);
    await expect(p.locator('.footnotes li')).toHaveCount(2);
    await expect(p.locator('dl dt').first()).toHaveText('Pad');
    await expect(p.locator('abbr[title="Hyper Text Markup Language"]').first()).toHaveText('HTML');
    await expect(p.locator('mark')).toHaveText('highlighted');
    await expect(p.locator('sub')).toHaveText('2');
    await expect(p.locator('kbd').first()).toHaveText('Ctrl');
    await expect(p).toContainText('🎉');
    // nothing stays literal that should have been rendered (the guide mentions the syntax only in `code`)
    const literal = await p.evaluate((pane) =>
        [...pane.querySelectorAll('p, li, td')]
            .filter((el) => el.firstChild?.nodeType === Node.TEXT_NODE) // not starting with `code`
            .map((el) => el.textContent.trim())
            .filter((t) => /^(:::|\[\^|\*\[)/.test(t)),
    );
    expect(literal).toEqual([]);

    // the source is shown, but cannot be edited
    await expect(alice.page.locator('.cm-content')).toHaveAttribute('contenteditable', 'false');

    // every pad links to it, in a new tab
    await createPad(alice.page);
    await expect(alice.page.getByRole('link', { name: 'Markdown guide' })).toHaveAttribute('target', '_blank');
});

test('[TOC] on its own line renders a linked table of contents; without it there is none', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    const filler = 'Some text.\n\n'.repeat(30);
    const text = [
        '# Plan',
        '',
        '[TOC]',
        '',
        '## Goals',
        filler,
        '### Must have',
        filler,
        '## Goals', // same name twice: the anchors must still differ
        filler,
        '## Risks & `edge` cases',
        filler,
    ].join('\n');
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), text);

    const toc = alice.page.locator('.preview-pane nav.toc');
    await expect(toc.locator('a')).toHaveText(['Plan', 'Goals', 'Must have', 'Goals', 'Risks & edge cases']);
    await expect(toc.locator('> ul > li > ul > li')).toHaveCount(3); // the ## headings under # Plan
    const hrefs = await toc.locator('a').evaluateAll((links) => links.map((a) => a.getAttribute('href')));
    expect(new Set(hrefs).size).toBe(5);
    for (const href of hrefs) await expect(alice.page.locator(`.preview-pane ${href}`)).toHaveCount(1);

    // a link scrolls the preview to the heading, without rebuilding the view
    await alice.page.evaluate(() => (document.querySelector('.cm-editor').dataset.marker = 'same'));
    await toc.locator('a', { hasText: 'Risks' }).click();
    await expect(alice.page.locator('.preview-pane h2', { hasText: 'Risks' })).toBeInViewport();
    await expect(alice.page.locator('.cm-editor[data-marker="same"]')).toHaveCount(1);

    // without [TOC] there is no table of contents
    await alice.page.evaluate(() => {
        const t = window.phpadSync.text;
        const s = t.toString();
        t.delete(s.indexOf('[TOC]'), '[TOC]'.length);
    });
    await expect(alice.page.locator('.preview-pane nav.toc')).toHaveCount(0);
});

test('the pad title travels in the URL path, live, so copied links have context; the hash stays free for sections', async ({
    browser,
}) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    const path = await createPad(alice.page);
    const url = () => alice.page.evaluate(() => decodeURIComponent(location.pathname + location.hash));

    await typeInEditor(alice.page, '# Team meeting: 2026/11/26\n\n## Goals\n\n[TOC]\n');
    await expect.poll(url).toBe(`${path}/Team-meeting-2026-11-26`);

    // renaming updates it, without adding history entries
    const historyLength = await alice.page.evaluate(() => history.length);
    await alice.page.evaluate(() => {
        const t = window.phpadSync.text;
        const at = t.toString().indexOf('Team meeting');
        t.delete(at, 'Team meeting'.length);
        t.insert(at, 'Retro');
    });
    await expect.poll(url).toBe(`${path}/Retro-2026-11-26`);
    expect(await alice.page.evaluate(() => history.length)).toBe(historyLength);

    // a jump to a section keeps the title, and a new title keeps the section
    await alice.page.locator('.preview-pane nav.toc a', { hasText: 'Goals' }).click();
    await expect.poll(url).toBe(`${path}/Retro-2026-11-26#h-goals`);
    await alice.page.evaluate(() => window.phpadSync.text.insert(2, 'Big '));
    await expect.poll(url).toBe(`${path}/Big-Retro-2026-11-26#h-goals`);
    await expect.poll(() => alice.page.evaluate(() => window.phpadSync.status)).toBe('synced');

    // links with an outdated title, or with the title in the hash (before it moved into the path), still
    // open the pad (a real page load) and are corrected
    for (const old of [`${path}/Something-old`, `${path}#Something-old`]) {
        await alice.page.goto('about:blank');
        await alice.page.goto(old);
        await expect.poll(url).toBe(`${path}/Big-Retro-2026-11-26`);
    }

    // the start page links carry it too, and so does a presentation's viewer link
    await alice.page.goto('/');
    await expect(alice.page.locator('.recent a').first()).toHaveAttribute('href', `${path}/Big-Retro-2026-11-26`);
    await alice.page.locator('.recent a').first().click();
    await alice.page.getByRole('button', { name: 'Present', exact: true }).click();
    await expect(alice.page).toHaveURL(/\/present\/[A-Za-z0-9_-]{22}\/Big-Retro-2026-11-26$/);
});

test('Ctrl+A in the editor selects its text, also after a click on the line numbers', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    await typeInEditor(alice.page, '# Hello\n\nworld');
    const selected = () => alice.page.evaluate(() => window.getSelection().toString());

    await alice.page.keyboard.press('ControlOrMeta+a');
    expect(await selected()).toBe('# Hello\n\nworld');

    // the line numbers are not part of the text: focus stays on the editor's scroll container
    await alice.page.locator('.preview-pane').click();
    await alice.page.locator('.cm-gutters').click({ force: true });
    await alice.page.keyboard.press('ControlOrMeta+a');
    expect(await selected()).toBe('# Hello\n\nworld');
    await expect(alice.page.locator('.cm-content')).toBeFocused();
});

test('while someone else types, a spinner runs in front of the tab title', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await typeInEditor(alice.page, '# Plans');
    await bob.page.goto(path);
    await expect(bob.page).toHaveTitle('Plans · phPad');
    await expect(alice.page).toHaveTitle('Plans · phPad'); // not for your own typing

    await typeInEditor(alice.page, '\n\nmore');
    await expect(bob.page).toHaveTitle(/^[⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏] Plans · phPad$/);
    await expect(alice.page).toHaveTitle('Plans · phPad');
    // a few seconds after the last edit it stops
    await expect(bob.page).toHaveTitle('Plans · phPad', { timeout: 10_000 });
});

test('"Format" tidies the Markdown for everyone, keeps phPad syntax, and Ctrl+Z undoes it', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    const messy = '# Notes\n* one\n* two\n\n|a|b|\n|-|-|\n|long cell|2|\n\n:::info\nBox\n:::\n\n==mark== [TOC]\n';
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), messy);
    await bob.page.goto(path);
    await expect(bob.page.locator('.cm-content')).toContainText('|long cell|2|');

    await alice.page.getByRole('button', { name: 'Format the Markdown' }).click();
    const formatted =
        '# Notes\n\n- one\n- two\n\n| a         | b   |\n| --------- | --- |\n| long cell | 2   |\n\n:::info\nBox\n:::\n\n==mark== [TOC]\n';
    await expect.poll(() => alice.page.evaluate(() => window.phpadSync.text.toString())).toBe(formatted);
    await expect.poll(() => bob.page.evaluate(() => window.phpadSync.text.toString())).toBe(formatted);

    await alice.page.locator('.cm-content').click();
    await alice.page.keyboard.press('ControlOrMeta+z');
    await expect.poll(() => alice.page.evaluate(() => window.phpadSync.text.toString())).toBe(messy);

    // the keyboard shortcut does the same; formatting twice changes nothing
    await alice.page.keyboard.press('Shift+Alt+F');
    await expect.poll(() => alice.page.evaluate(() => window.phpadSync.text.toString())).toBe(formatted);
    await alice.page.getByRole('button', { name: 'Format the Markdown' }).click();
    await expect(alice.page.getByText('Already formatted')).toBeVisible();
});

test('diagrams: Mermaid and Graphviz blocks are drawn, errors are shown', async ({ browser }) => {
    test.setTimeout(60_000);
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    const errors = [];
    alice.page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
    await alice.page.evaluate(() =>
        window.phpadSync.text.insert(
            0,
            '# Diagrams\n\n```mermaid\ngraph LR\n  Start --> Finish\n```\n\n```dot\ndigraph { a -> b }\n```\n\n```graphviz\ndigraph { broken -> }\n```\n',
        ),
    );
    const preview = alice.page.locator('.preview-pane');
    const mermaid = preview.locator('.diagram[data-diagram=mermaid] svg');
    await expect(mermaid).toBeVisible({ timeout: 20_000 });
    await expect(mermaid).toContainText('Start');
    await expect(mermaid).toContainText('Finish');
    const graphviz = preview.locator('.diagram[data-diagram=graphviz] svg');
    await expect(graphviz).toHaveCount(1, { timeout: 20_000 });
    await expect(graphviz).toContainText('a');
    await expect(preview.locator('.diagram-error')).toContainText('Graphviz');
    // nothing executable may come through: the drawings are sanitized SVG
    expect(await preview.locator('.diagram script, .diagram foreignObject').count()).toBe(0);
    expect(errors.filter((e) => /Content Security Policy|wasm/i.test(e))).toEqual([]);
});

test('math: $inline$, $$display$$ and ```math are drawn with KaTeX; prices stay text', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    const text =
        'Euler: $e^{i\\pi}+1=0$, costs $5 and $10.\n\n$$\n\\sum_{i=1}^n i = \\frac{n(n+1)}{2}\n$$\n\n```math\na^2+b^2=c^2\n```\n\nBroken: $\\frac{1}{$ and $\\href{javascript:alert(1)}{x}$\n';
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), text);
    const p = alice.page.locator('.preview-pane');
    await expect(p.locator('.math .katex').first()).toBeVisible({ timeout: 15_000 });
    await expect(p.locator('.math-display .katex-display')).toHaveCount(2);
    await expect(p).toContainText('costs $5 and $10.');
    // a TeX error shows the source in red instead of breaking the page; no javascript: link gets through
    await expect(p.locator('.katex-error').first()).toBeVisible();
    expect(await p.locator('a[href^="javascript"]').count()).toBe(0);
    // the KaTeX fonts load
    await expect
        .poll(() =>
            alice.page.evaluate(() =>
                [...document.fonts].some((f) => f.family.includes('KaTeX') && f.status === 'loaded'),
            ),
        )
        .toBe(true);
});

test('downloads: Markdown, a standalone web page, and printing only the pad', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    await createPad(alice.page);
    const png = Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
        'base64',
    );
    await alice.page.locator('input[type=file]').setInputFiles({ name: 'dot.png', mimeType: 'image/png', buffer: png });
    await expect(editorText(alice.page)).toContainText('![dot](/img/');
    const image = (await alice.page.evaluate(() => window.phpadSync.text.toString())).trim();
    await alice.page.evaluate(() => window.phpadSync.text.delete(0, window.phpadSync.text.length));
    const text = `# Trip plan\n\n- [x] book\n\nArea $a^2$\n\n${image}\n\n\`\`\`dot\ndigraph { a -> b }\n\`\`\`\n`;
    await alice.page.evaluate((t) => window.phpadSync.text.insert(0, t), text);
    await expect(alice.page).toHaveTitle('Trip plan · phPad');
    const download = async (item) => {
        await alice.page.getByRole('button', { name: 'Download' }).click();
        const [file] = await Promise.all([
            alice.page.waitForEvent('download'),
            alice.page.getByRole('menuitem', { name: item }).click(),
        ]);
        const chunks = [];
        for await (const c of await file.createReadStream()) chunks.push(c);
        return { name: file.suggestedFilename(), body: Buffer.concat(chunks).toString('utf8') };
    };

    const md = await download('Markdown (.md)');
    expect(md).toEqual({ name: 'Trip-plan.md', body: text });

    const html = await download('Web page (.html)');
    expect(html.name).toBe('Trip-plan.html');
    expect(html.body).toContain('<title>Trip plan</title>');
    expect(html.body).toContain('<h1');
    expect(html.body).toContain('<svg'); // the diagram, drawn
    expect(html.body).toContain('<math'); // the formula, as MathML
    expect(html.body).toMatch(/<img [^>]*src="data:image\/png;base64,[A-Za-z0-9+/=]{20,}"/); // the image, inside the file
    expect(html.body).not.toContain('/img/');
    expect(html.body).not.toMatch(/<script|data-line|\/assets\//); // self-contained and inert

    // printing shows only the rendered pad
    await alice.page.evaluate(
        () => (window.print = () => (window.printed = document.querySelector('.print-root')?.textContent)),
    );
    await alice.page.getByRole('button', { name: 'Download' }).click();
    await alice.page.getByRole('menuitem', { name: 'Print or save as PDF' }).click();
    await expect.poll(() => alice.page.evaluate(() => window.printed)).toContain('Trip plan');
});

test('light or dark: follows the system unless chosen, the choice is remembered', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await alice.page.emulateMedia({ colorScheme: 'light' });
    await login(alice.page, 'user');
    await createPad(alice.page);
    const background = () => alice.page.evaluate(() => getComputedStyle(document.body).backgroundColor);
    const light = await background();

    await alice.page.getByLabel('Theme').selectOption('dark');
    await expect.poll(background).not.toBe(light);
    const dark = await background();
    await alice.page.reload();
    await expect.poll(background).toBe(dark); // remembered in this browser

    // "System" follows the system again, also when it changes
    await alice.page.getByLabel('Theme').selectOption('');
    await expect.poll(background).toBe(light);
    await alice.page.emulateMedia({ colorScheme: 'dark' });
    await expect.poll(background).toBe(dark);
    // and "Light" wins over a dark system
    await alice.page.getByLabel('Theme').selectOption('light');
    await expect.poll(background).toBe(light);
});
