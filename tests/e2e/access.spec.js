import {
    createPad,
    editorText,
    expect,
    login,
    newUser,
    readConfig,
    resetConfig,
    test,
    typeInEditor,
    writeConfig,
} from './helpers.js';

test.beforeEach(resetConfig);

test('public-read: anonymous people can read but not edit', async ({ browser }) => {
    const writer = await newUser(browser, 'Writer');
    await login(writer.page, 'user');
    const path = await createPad(writer.page);
    await typeInEditor(writer.page, '# Shared');

    const reader = await newUser(browser, 'Reader');
    await reader.page.goto(path); // has a name already, so no dialog: reading needs no login here
    await expect(editorText(reader.page)).toContainText('Shared');
    await expect(editorText(reader.page)).toHaveAttribute('contenteditable', 'false');
    await expect(reader.page.locator('.pad-foot')).toContainText('read only');
});

test('private: nothing is visible without the password', async ({ browser }) => {
    const writer = await newUser(browser, 'Writer');
    await login(writer.page, 'user');
    const path = await createPad(writer.page);
    await typeInEditor(writer.page, '# Secret');
    writeConfig({ access: 'private' });

    const stranger = await newUser(browser, 'Stranger');
    const response = await stranger.page.request.get(`/api${path.replace('/p/', '/pads/')}`);
    expect(response.status()).toBe(401);

    await stranger.page.goto(path);
    await expect(stranger.page.getByRole('button', { name: 'Read only' })).toHaveCount(0);
    await stranger.page.getByLabel('Password').fill('wrong');
    await stranger.page.getByRole('button', { name: 'Join' }).click();
    await expect(stranger.page.getByRole('alert')).toHaveText('Wrong password.');

    await stranger.page.getByLabel('Password').fill('user');
    await stranger.page.getByRole('button', { name: 'Join' }).click();
    await expect(editorText(stranger.page)).toContainText('Secret');
});

test('public: anyone can create and edit pads', async ({ browser }) => {
    writeConfig({ access: 'public' });
    const anon = await newUser(browser, 'Anon');
    const path = await createPad(anon.page);
    await typeInEditor(anon.page, '# Open pad');

    const other = await newUser(browser, 'Other');
    await other.page.goto(path);
    await expect(editorText(other.page)).toContainText('Open pad');
});

test('removing a password from the config logs out everyone who used it', async ({ browser }) => {
    const { context, page } = await newUser(browser, 'Rotating');
    await login(page, 'user');
    await page.goto('/');
    await expect(page.getByRole('button', { name: 'Log out' })).toBeVisible();

    // replace the user password with a different one: the cookie was bound to the old hash
    const current = readConfig();
    const admin = current.passwords.admin;
    writeConfig({ passwords: { user: [], admin } });
    await page.reload();
    await expect(page.getByRole('button', { name: 'Log in' }).first()).toBeVisible();
    await context.close();
});

test('wrong passwords are rate limited', async ({ browser }) => {
    writeConfig({ rate_limits: true });
    const { page } = await newUser(browser, 'Guesser');
    await page.goto('/');
    const statuses = await page.evaluate(async () => {
        const out = [];
        for (let i = 0; i < 12; i++) {
            const res = await fetch('/api/login', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: '{"password":"guess"}',
            });
            out.push(res.status);
        }
        return out;
    });
    expect(statuses).toContain(429);
});

test('removing a password also stops live updates on connections opened with it', async ({ browser }) => {
    writeConfig({ access: 'private' });
    const alice = await newUser(browser, 'Alice');
    const bob = await newUser(browser, 'Bob');
    await login(alice.page, 'admin');
    await login(bob.page, 'user');
    const path = await createPad(alice.page);
    await typeInEditor(alice.page, 'before');
    await bob.page.goto(path);
    await expect(editorText(bob.page)).toContainText('before');

    // the user password is revoked; Bob's live connection is still open in nginx
    const { passwords } = readConfig();
    writeConfig({ access: 'private', passwords: { user: [], admin: passwords.admin } });
    await typeInEditor(alice.page, ' secret after');
    await bob.page.waitForTimeout(3000);
    await expect(editorText(bob.page)).not.toContainText('secret after');

    // and as soon as Bob's tab talks to the server again, it reloads and has to log in
    await editorText(bob.page).click();
    await bob.page.keyboard.type('x');
    await expect(bob.page.getByLabel('Password')).toBeVisible({ timeout: 10_000 });
});

test('typing where one cannot edit explains why', async ({ browser }) => {
    const writer = await newUser(browser, 'Writer');
    await login(writer.page, 'user');
    const path = await createPad(writer.page);

    const reader = await newUser(browser, 'Reader');
    await reader.page.goto(path); // public-read: reading needs no login
    await reader.page.locator('.cm-content').click();
    await reader.page.keyboard.type('x');
    await expect(reader.page.getByRole('status').filter({ hasText: 'Log in' })).toBeVisible();
    expect(await reader.page.evaluate(() => window.phpadSync.text.toString())).toBe('');

    await reader.page.goto('/help');
    await reader.page.locator('.cm-content').click();
    await reader.page.keyboard.press('Enter');
    await expect(reader.page.getByRole('status').filter({ hasText: 'read-only example' })).toBeVisible();
    // moving around and selecting is not editing
    const toasts = reader.page.locator('.toast');
    await expect(toasts).toHaveCount(0, { timeout: 6000 });
    await reader.page.keyboard.press('ArrowDown');
    await reader.page.keyboard.press('ControlOrMeta+a');
    await reader.page.keyboard.press('ControlOrMeta+c');
    await expect(toasts).toHaveCount(0);
});
