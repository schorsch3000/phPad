import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import {
    DATA,
    createPad,
    editorText,
    expect,
    login,
    newUser,
    resetConfig,
    startNginx,
    stopNginx,
    test,
    typeInEditor,
    writeConfig,
} from './helpers.js';

test.beforeEach(resetConfig);
test.afterEach(() => startNginx()); // in case a test failed while nginx was down

test('an nginx restart loses nothing: edits made while it was down arrive afterwards', async ({ browser }) => {
    test.setTimeout(60_000);
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await bob.page.goto(path);
    await typeInEditor(alice.page, 'before restart');
    await expect(editorText(bob.page)).toContainText('before restart');

    await stopNginx();
    await typeInEditor(alice.page, ' / while down');
    await expect(alice.page.locator('.status')).toContainText('Offline');

    // closing the tab now would lose the edit: the browser asks first
    const asked = new Promise((resolve) =>
        alice.page.once('dialog', (d) => {
            resolve(d.type());
            d.dismiss();
        }),
    );
    await alice.page.close({ runBeforeUnload: true });
    expect(await asked).toBe('beforeunload');

    startNginx();
    await expect(alice.page.locator('.status')).toContainText('Synced', { timeout: 30_000 });
    await expect(editorText(bob.page)).toContainText('while down', { timeout: 30_000 });
    await expect(bob.page.locator('.status')).toContainText('Synced');
});

test('a change too large for one nchan message still reaches everyone', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toBeVisible();

    // ~100 KB in one edit: more than the server sends inline, so it publishes only a reference
    await alice.page.evaluate(() => {
        const lines = Array.from({ length: 2000 }, (_, i) => `line ${i} ${'x'.repeat(40)}`);
        window.phpadSync.text.insert(0, `# Big paste\n${lines.join('\n')}\nEND OF PASTE\n`);
    });
    await expect
        .poll(() => bob.page.evaluate(() => window.phpadSync.text.toString().includes('END OF PASTE')))
        .toBe(true);
    await expect(bob.page.locator('.preview-pane h1')).toHaveText('Big paste');
});

test('leaving a pad removes the cursor at once; names can be changed', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await typeInEditor(alice.page, 'hello');
    await bob.page.goto(path);
    await editorText(bob.page).click();
    await expect(alice.page.locator('.pad-foot')).toContainText('2 online');

    await bob.page.getByRole('button', { name: /Your name: Bob/ }).click();
    await bob.page.getByRole('dialog').getByLabel('Your name').fill('Robert');
    await bob.page.getByRole('button', { name: 'Save' }).click();
    await expect(alice.page.locator('.avatar[title="Robert"]')).toBeVisible();

    await bob.context.close();
    // well under the 30 s awareness timeout
    await expect(alice.page.locator('.pad-foot')).toContainText('1 online', { timeout: 5_000 });
});

test('switching to another tab hides the cursor but keeps the user online', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await typeInEditor(alice.page, 'hello');
    await bob.page.goto(path);
    const aliceCursor = bob.page.locator('.cm-ySelectionInfo', { hasText: 'Alice' });
    await expect(aliceCursor).toBeAttached();

    // Alice switches to another tab
    await alice.page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await expect(aliceCursor).toHaveCount(0);
    await expect(bob.page.locator('.pad-foot')).toContainText('2 online');

    // and comes back. A real tab switch blurs and refocuses the editor, which brings the cursor back;
    // the simulated one does not, so moving the cursor stands in for that editor update.
    await alice.page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await alice.page.keyboard.press('ArrowLeft');
    await expect(aliceCursor).toBeAttached();
});

test('a deploy or a config change reloads open pages, without losing what was just typed', async ({ browser }) => {
    const manifestFile = new URL('../../htdocs/assets/manifest.json', import.meta.url).pathname;
    const original = readFileSync(manifestFile, 'utf8');
    try {
        const alice = await newUser(browser, 'Alice');
        await login(alice.page, 'user');
        await createPad(alice.page);
        const reloaded = () => alice.page.evaluate(() => window.marker === undefined);

        // config change: the next request notices, the page reloads, the typed text survives
        await alice.page.evaluate(() => (window.marker = 1));
        writeConfig({ code_theme: 'nord' });
        await typeInEditor(alice.page, 'typed right before the reload');
        await expect.poll(reloaded, { timeout: 10_000 }).toBe(true);
        await expect(editorText(alice.page)).toContainText('typed right before the reload');

        // deploy: a new build id in the manifest
        await alice.page.evaluate(() => (window.marker = 1));
        writeFileSync(manifestFile, original.replace(/"build": "[^"]+"/, '"build": "simulated-deploy"'));
        await typeInEditor(alice.page, ' and after');
        await expect.poll(reloaded, { timeout: 10_000 }).toBe(true);
        await expect(editorText(alice.page)).toContainText('and after');
    } finally {
        writeFileSync(manifestFile, original);
    }
});

test('cursor updates go out at most every 250 ms and end with the final position', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await typeInEditor(alice.page, 'x'.repeat(60));
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toContainText('xxxx');
    await alice.page.waitForTimeout(500);

    // typing keeps the cursor's (relative) position; moving it is what produces updates
    let sent = 0;
    alice.page.on('request', (r) => r.url().endsWith('/awareness') && sent++);
    const started = Date.now();
    for (let i = 0; i < 40; i++) {
        await alice.page.keyboard.press('ArrowLeft');
        await alice.page.waitForTimeout(40); // 25 moves per second
    }
    const seconds = (Date.now() - started) / 1000;
    await alice.page.waitForTimeout(500);
    expect(sent).toBeGreaterThan(2);
    expect(sent).toBeLessThanOrEqual(Math.ceil(seconds * 4) + 2);

    // the last update carries the final position
    const own = await alice.page.evaluate(() => JSON.stringify(window.phpadSync.awareness.getLocalState().cursor));
    const seenByBob = () =>
        bob.page.evaluate(() => {
            const state = [...window.phpadSync.awareness.getStates().values()].find((s) => s.user?.name === 'Alice');
            return JSON.stringify(state?.cursor);
        });
    await expect.poll(seenByBob).toBe(own);
});

test('an edit whose live message got lost still arrives (periodic reconciliation)', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'user');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toBeVisible();

    // Bob's live connection stays up but drops the next update messages, as if their publish had failed
    await bob.page.evaluate(() => {
        const sync = window.phpadSync;
        const handle = sync.handle.bind(sync);
        sync.handle = (msg) => (msg.type === 'update' ? undefined : handle(msg));
        sync.reconcileEvery = 2000;
    });
    await typeInEditor(alice.page, 'sent while Bob missed it');
    await expect(editorText(bob.page)).toContainText('sent while Bob missed it', { timeout: 10_000 });
});

/** Runs SQL against the test stack's database. */
function sql(query, ...params) {
    const code =
        '$db = new PDO("sqlite:" . $argv[1]); $s = $db->prepare($argv[2]); $s->execute(array_slice($argv, 3)); echo json_encode($s->fetchAll(PDO::FETCH_NUM));';
    return JSON.parse(
        execFileSync('php', ['-r', code, `${DATA}/phpad.sqlite`, query, ...params], { encoding: 'utf8' }),
    );
}

test('edits the server lost come back from the open tabs when they reconnect', async ({ browser }) => {
    test.setTimeout(60_000);
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    const path = await createPad(alice.page);
    const id = path.split('/')[2];
    await typeInEditor(alice.page, 'kept only by the open tab');
    await expect(alice.page.locator('.status')).toContainText('Synced');

    // the server loses everything it had stored for the pad (a crash before the write buffer or the
    // page cache reached the disk), once the edits are in the database file
    await expect
        .poll(() => sql('SELECT count(*) FROM updates WHERE pad = (SELECT num FROM pads WHERE id = ?)', id)[0][0], {
            timeout: 10_000,
        })
        .toBeGreaterThan(0);
    sql('DELETE FROM updates WHERE pad = (SELECT num FROM pads WHERE id = ?)', id);
    sql('DELETE FROM checkpoints WHERE pad = (SELECT num FROM pads WHERE id = ?)', id);

    // the server comes back: the tab reconnects and gives back what the server is missing
    await stopNginx();
    await expect(alice.page.locator('.status')).toContainText('Offline');
    startNginx();
    await expect(alice.page.locator('.status')).toContainText('Synced', { timeout: 30_000 });

    const bob = await newUser(browser, 'Bob');
    await login(bob.page, 'user');
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toContainText('kept only by the open tab', { timeout: 15_000 });
});

test('malformed Yjs data is refused, and a bad stored update cannot keep a pad from loading', async ({ browser }) => {
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    const path = await createPad(alice.page);
    const id = path.split('/')[2];
    await typeInEditor(alice.page, '# Still here');
    await expect(alice.page.locator('.status')).toContainText('Synced');

    // a cut-off update, a count of 4 billion (it hung Yjs), a broken cursor update, a broken version
    const statuses = await alice.page.evaluate(async (pad) => {
        const me = await (await fetch('/api/me')).json();
        const post = async (url, body) =>
            (
                await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.csrf },
                    body: JSON.stringify(body),
                })
            ).status;
        return [
            await post(`/api/pads/${pad}/updates`, { steps: [{ t: 0, u: 'AQHC' }] }),
            await post(`/api/pads/${pad}/updates`, { steps: [{ t: 0, u: '/////w8=' }] }),
            await post(`/api/pads/${pad}/awareness`, { data: 'BQc=' }),
            await post(`/api/pads/${pad}/checkpoints`, { upto_seq: 0, state: 'AQHC', text: 'x', kind: 'auto' }),
        ];
    }, id);
    expect(statuses).toEqual([400, 400, 400, 400]);

    // older data was never checked: a stored update Yjs cannot apply is skipped, the rest loads
    sql(
        "INSERT INTO updates (seq, pad, data, created_at) VALUES ((SELECT seq + 1 FROM sqlite_sequence WHERE name = 'updates'), (SELECT num FROM pads WHERE id = ?), X'0101C2', 0)",
        id,
    );
    const carol = await newUser(browser, 'Carol');
    await login(carol.page, 'user');
    await carol.page.goto(path);
    await expect(editorText(carol.page)).toContainText('Still here');
    await expect(carol.page.locator('.status')).toContainText('Synced');
    await typeInEditor(carol.page, ' and editable');
    await expect(editorText(alice.page)).toContainText('Still here and editable');
});
