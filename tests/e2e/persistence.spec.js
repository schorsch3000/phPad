import {
    createPad,
    editorText,
    expect,
    login,
    newUser,
    resetConfig,
    restartServer,
    test,
    typeInEditor,
} from './helpers.js';

test.beforeEach(resetConfig);

// 1x1 red PNG
const PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
    'base64',
);

test('pads, history and images survive a restart of the whole server', async ({ browser }) => {
    test.setTimeout(60_000);
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');

    // pad 1: a saved version, an image, and edits after the version (stored as updates only)
    const first = await createPad(alice.page);
    await typeInEditor(alice.page, '# Kept\n\nfirst version');
    await expect(alice.page.locator('.status')).toContainText('Synced');
    await alice.page.evaluate(() => window.phpadSync.checkpoint('auto'));
    await alice.page.locator('input[type=file]').setInputFiles({ name: 'dot.png', mimeType: 'image/png', buffer: PNG });
    await expect(editorText(alice.page)).toContainText('![dot](/img/');
    await typeInEditor(alice.page, '\n\nwritten after the version');
    await expect(alice.page.locator('.status')).toContainText('Synced');
    const firstText = await alice.page.evaluate(() => window.phpadSync.text.toString());
    const image = firstText.match(/\/img\/[A-Za-z0-9_-]+/)[0];

    // pad 2: typed just before the restart, so its edits may still wait in the write buffer
    const second = await createPad(alice.page);
    await typeInEditor(alice.page, '# Fresh\n\ntyped right before the restart');
    await expect(alice.page.locator('.status')).toContainText('Synced');
    const secondText = await alice.page.evaluate(() => window.phpadSync.text.toString());

    // no open tab may give anything back after the restart: everything must come from the server
    await alice.context.close();
    await restartServer();

    const bob = await newUser(browser, 'Bob');
    await login(bob.page, 'user');
    await bob.page.goto(first);
    await expect.poll(() => bob.page.evaluate(() => window.phpadSync?.text.toString())).toBe(firstText);
    await expect(bob.page.locator('.preview-pane img')).toBeVisible();
    expect(await bob.page.locator('.preview-pane img').evaluate((el) => el.naturalWidth)).toBe(1);
    expect((await bob.page.request.get(image)).status()).toBe(200);
    await bob.page.getByRole('button', { name: 'History' }).click();
    await expect(bob.page.locator('.history-item')).not.toHaveCount(0);

    await bob.page.goto(second);
    await expect.poll(() => bob.page.evaluate(() => window.phpadSync?.text.toString())).toBe(secondText);

    // the admin list has both, with their titles once a version is saved
    await bob.page.evaluate(() => window.phpadSync.checkpoint('auto'));
    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    const pads = await admin.page.evaluate(async () => (await fetch('/api/admin/pads')).json());
    const titles = Object.fromEntries(pads.map((p) => [p.id, p.title]));
    expect(titles[first.split('/')[2]]).toBe('Kept');
    expect(titles[second.split('/')[2]]).toBe('Fresh');
});

test('without the flush request, edits are still written within seconds by themselves', async ({ browser }) => {
    test.setTimeout(60_000);
    const alice = await newUser(browser, 'Alice');
    await login(alice.page, 'user');
    const path = await createPad(alice.page);
    await typeInEditor(alice.page, '# Waiting\n\nin the write buffer');
    await expect(alice.page.locator('.status')).toContainText('Synced');
    const text = await alice.page.evaluate(() => window.phpadSync.text.toString());
    await alice.context.close();

    // the write buffer writes after about 2 s on its own (PHPAD_WRITE_BUFFER_SECONDS)
    await new Promise((r) => setTimeout(r, 4000));
    await restartServer({ flush: false });

    const bob = await newUser(browser, 'Bob');
    await login(bob.page, 'user');
    await bob.page.goto(path);
    await expect.poll(() => bob.page.evaluate(() => window.phpadSync?.text.toString())).toBe(text);
});
