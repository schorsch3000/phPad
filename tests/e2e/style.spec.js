import { createPad, editorText, expect, login, newUser, resetConfig, test, typeInEditor } from './helpers.js';

/** Publishes $source as the site style through the API, from a page logged in as admin. */
async function publishStyle(page, source) {
    const status = await page.evaluate(async (src) => {
        const me = await (await fetch('/api/me')).json();
        const res = await fetch('/api/style', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.csrf },
            body: JSON.stringify({ source: src, base: me.style.hash, force: true }),
        });
        return res.status;
    }, source);
    expect(status).toBe(200);
}

const accent = (page) =>
    page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--accent').trim());

test.beforeEach(resetConfig);

// the style belongs to the whole (test) site: leave none behind for the other tests
test.afterEach(async ({ browser }) => {
    const admin = await newUser(browser, 'Cleanup');
    await login(admin.page, 'admin');
    await publishStyle(admin.page, '');
});

test('an admin publishes a style; open pages switch to it without reloading', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await createPad(user.page);
    await typeInEditor(user.page, 'typed before');
    await user.page.evaluate(() => (window.notReloaded = true));
    expect(await accent(user.page)).toBe('#474a8a');

    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await admin.page.goto('/');
    await admin.page.getByRole('button', { name: 'Site style' }).click();
    await expect(admin.page).toHaveURL(/\/admin\/style$/);
    await expect(editorText(admin.page)).toContainText("Your site's own style");
    await expect(admin.page.locator('.status')).toHaveText('Not published yet');

    // replace the template; the page shows the result while typing
    await admin.page.locator('.cm-content').click();
    await admin.page.keyboard.press('ControlOrMeta+a');
    await admin.page.keyboard.type('---\ntitle: Team notes\n---\n:root{--accent:#0b7285;}\n');
    await expect.poll(() => accent(admin.page)).toBe('#0b7285');
    await expect(admin.page).toHaveTitle('Site style · Team notes');
    await expect(admin.page.locator('.status')).toHaveText('Unpublished changes');
    const tryIt = admin.page.getByRole('button', { name: 'Try it here' });
    await tryIt.click();
    await expect.poll(() => accent(admin.page)).toBe('#474a8a');
    await tryIt.click();
    await expect.poll(() => accent(admin.page)).toBe('#0b7285');

    await admin.page.getByRole('button', { name: 'Publish' }).click();
    await expect(admin.page.getByText('Published. Open pages switch to it')).toBeVisible();
    await expect(admin.page.locator('.status')).toHaveText('Published');
    await expect(editorText(admin.page)).toContainText('--accent: #0b7285;'); // formatted before publishing

    // the pad tab picks it up with its next request: here, the next keystrokes
    await typeInEditor(user.page, ' and after');
    await expect.poll(() => accent(user.page)).toBe('#0b7285');
    await expect(user.page).toHaveTitle(/· Team notes$/);
    expect(await user.page.evaluate(() => window.notReloaded)).toBe(true);
    await expect(editorText(user.page)).toContainText('typed before and after');

    // the history lists it; the editor page itself never uses the published style
    await admin.page.getByRole('button', { name: 'History' }).click();
    await expect(admin.page.locator('.history-item')).toContainText(['In use · Team notes']);
    await admin.page.reload();
    await expect(admin.page.locator('.status')).toHaveText('Published');
    await expect(admin.page.locator('#custom-style')).toHaveCount(0);
});

test('unpublished changes survive a reload, and the history loads an old version back', async ({ browser }) => {
    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await publishStyle(admin.page, ':root {\n    --accent: #111111;\n}\n');
    await publishStyle(admin.page, ':root {\n    --accent: #222222;\n}\n');
    await admin.page.goto('/admin/style');
    await expect(editorText(admin.page)).toContainText('#222222');

    await typeInEditor(admin.page, '\n/* draft */');
    await expect(admin.page.locator('.status')).toHaveText('Unpublished changes');
    await admin.page.reload();
    await expect(admin.page.getByText('Your unpublished changes are back.')).toBeVisible();
    await expect(editorText(admin.page)).toContainText('/* draft */');

    await admin.page.getByRole('button', { name: 'History' }).click();
    await admin.page.locator('.history-item').nth(1).click();
    await expect(admin.page.locator('.history-preview')).toContainText('#111111');
    await admin.page.getByRole('button', { name: 'Load into the editor' }).click();
    await expect(editorText(admin.page)).toContainText('#111111');
    await expect(editorText(admin.page)).not.toContainText('/* draft */');
    await expect.poll(() => accent(admin.page)).toBe('#111111');
});

test('Prettier refuses broken CSS before it is published', async ({ browser }) => {
    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await admin.page.goto('/admin/style');
    await expect(admin.page.locator('.status')).toHaveText(/^(Published|Not published yet)$/);
    const before = await admin.page.evaluate(async () => (await (await fetch('/api/me')).json()).style.hash);
    await admin.page.locator('.cm-content').click();
    await admin.page.keyboard.press('ControlOrMeta+a');
    await admin.page.keyboard.type(':root { --accent: red;');
    await admin.page.getByRole('button', { name: 'Publish' }).click();
    await expect(admin.page.getByText(/Not published, Prettier cannot read it/)).toBeVisible();
    const after = await admin.page.evaluate(async () => (await (await fetch('/api/me')).json()).style.hash);
    expect(after).toBe(before);
});

test('a style that hides everything cannot lock the admin out', async ({ browser }) => {
    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await publishStyle(admin.page, 'body { display: none; }\n');

    await admin.page.goto('/');
    await expect(admin.page.locator('body')).toBeHidden();
    await admin.page.goto('/?nocustom');
    await expect(admin.page.getByRole('button', { name: 'Site style' })).toBeVisible();
    // the editor tries out what it shows: hidden as well, except with ?nocustom
    await admin.page.goto('/admin/style');
    await expect(admin.page.locator('body')).toBeHidden();
    await admin.page.goto('/admin/style?nocustom');
    await expect(editorText(admin.page)).toContainText('display: none');
    await expect(admin.page.getByRole('button', { name: 'Try it here' })).toHaveAttribute('aria-pressed', 'false');
});

test('only admins get the style editor', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await user.page.goto('/admin/style');
    await expect(user.page.getByText('Only admins can change the site style.')).toBeVisible();
    await expect(user.page.locator('.cm-content')).toHaveCount(0);
});
