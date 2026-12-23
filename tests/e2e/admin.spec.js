import { createPad, expect, login, newUser, resetConfig, test, typeInEditor, writeConfig } from './helpers.js';

test.beforeEach(resetConfig);

test('admins list all pads and delete one; people on it see that it is gone', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    const path = await createPad(user.page);
    await typeInEditor(user.page, '# To be deleted');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto')); // stores the title on the server

    // normal users have no admin controls and the API refuses them
    await expect(user.page.getByRole('button', { name: 'Admin ▾' })).toHaveCount(0);
    const status = await user.page.evaluate(async () => (await fetch('/api/pads/all')).status);
    expect(status).toBe(403);

    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await admin.page.goto('/');
    await admin.page.getByRole('link', { name: 'All pads' }).click();
    const row = admin.page.locator('.admin-table tr', { hasText: 'To be deleted' });
    await expect(row).toBeVisible();

    admin.page.once('dialog', (d) => d.accept());
    await row.getByRole('button', { name: /Delete/ }).click();
    await expect(row).toHaveCount(0);

    await expect(user.page.getByText('This pad was deleted')).toBeVisible();
    const gone = await admin.page.evaluate(
        async (p) => (await fetch(`/api${p.replace('/p/', '/pads/')}`)).status,
        path,
    );
    expect(gone).toBe(404);
});

test('the admin menu works with the keyboard', async ({ browser }) => {
    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await createPad(admin.page);

    const trigger = admin.page.getByRole('button', { name: 'Admin ▾' });
    await trigger.focus();
    await admin.page.keyboard.press('ArrowDown');
    await expect(admin.page.getByRole('menuitem', { name: 'All pads' })).toBeFocused();
    await admin.page.keyboard.press('ArrowDown');
    await expect(admin.page.getByRole('menuitem', { name: 'Site style' })).toBeFocused();
    await admin.page.keyboard.press('ArrowDown');
    await expect(admin.page.getByRole('menuitem', { name: 'Delete this pad' })).toBeFocused();
    await admin.page.keyboard.press('ArrowDown');
    await expect(admin.page.getByRole('menuitem', { name: 'All pads' })).toBeFocused();
    await admin.page.keyboard.press('Escape');
    await expect(admin.page.getByRole('menu')).toBeHidden();
    await expect(trigger).toBeFocused();

    await admin.page.keyboard.press('Enter');
    await expect(admin.page.getByRole('menuitem', { name: 'All pads' })).toBeFocused();
    await admin.page.keyboard.press('Enter');
    await expect(admin.page.getByRole('dialog')).toContainText('pad');
    await expect(admin.page.getByRole('button', { name: 'Refresh' })).toBeVisible();
});

test('a pad that does not exist (deleted earlier, or a wrong link) says so instead of retrying forever', async ({
    browser,
}) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    // its live connection fails with 404, which EventSource does not report: the page has to ask the API
    await user.page.goto('/p/AAAAAAAAAAAAAAAAAAAAAA');
    await expect(user.page.getByText('This pad does not exist')).toBeVisible();
    await expect(user.page.getByText('Offline, retrying')).toHaveCount(0);
});

test('the start page marks pads that no longer exist and removes them on request', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    const keep = await createPad(user.page);
    await typeInEditor(user.page, '# Stays');
    const doomed = await createPad(user.page);
    await typeInEditor(user.page, '# Goes away');
    await user.page.goto('/');
    await expect(user.page.locator('.recent li')).toHaveCount(2);
    await expect(user.page.locator('.recent .missing')).toHaveCount(0);
    await expect(user.page.getByRole('button', { name: /missing pad/ })).toBeHidden();

    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    const status = await admin.page.evaluate(async (p) => {
        const me = await (await fetch('/api/me')).json();
        return (
            await fetch(`/api${p.replace('/p/', '/pads/')}`, { method: 'DELETE', headers: { 'X-CSRF-Token': me.csrf } })
        ).status;
    }, doomed);
    expect(status).toBe(200);

    await user.page.reload();
    const gone = user.page.locator('.recent li.missing');
    await expect(gone).toContainText('Goes away');
    await expect(gone).toContainText('no longer exists');
    await user.page.getByRole('button', { name: 'Remove 1 missing pad' }).click();
    await expect(user.page.locator('.recent li')).toHaveCount(1);
    await expect(user.page.locator('.recent li')).toContainText('Stays');
    await expect(user.page.getByRole('button', { name: /missing pad/ })).toBeHidden();
    expect(keep).not.toBe(doomed);
});

test('admins search pads by title and text', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await createPad(user.page);
    await typeInEditor(user.page, '# Garden plan\n\nPlant the tomatoes in May.');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto')); // search reads the saved version
    await createPad(user.page);
    await typeInEditor(user.page, '# Shopping\n\nMilk and bread.');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto'));

    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await admin.page.goto('/');
    await admin.page.getByRole('link', { name: 'All pads' }).click();
    const search = admin.page.getByRole('searchbox', { name: 'Search pads' });

    await search.fill('TOMATOES');
    const rows = admin.page.locator('.admin-table tbody tr');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Garden plan');
    await expect(rows.first().locator('.search-snippet mark')).toHaveText('tomatoes');

    await search.fill('shopping');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Shopping');

    await search.fill('nothing like this');
    await expect(admin.page.getByText('Nothing found.')).toBeVisible();
    await search.fill('');
    await expect(rows).not.toHaveCount(0);

    // only admins may search
    const status = await user.page.evaluate(async () => (await fetch('/api/pads/all?q=milk')).status);
    expect(status).toBe(403);
});

test('with pad_list "logged-in", users get the list of all pads, without delete buttons', async ({ browser }) => {
    writeConfig({ pad_list: 'logged-in' });
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    const path = await createPad(user.page);
    await typeInEditor(user.page, '# Listed for users');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto')); // stores the title on the server

    // in the pad: a button of its own (admins have it in their menu)
    await user.page.getByRole('button', { name: 'All pads' }).click();
    const row = user.page.locator('.admin-table tr', { hasText: 'Listed for users' });
    await expect(row).toBeVisible();
    await expect(row.getByRole('link', { name: 'Listed for users' })).toHaveAttribute('href', new RegExp(path));
    await expect(user.page.locator('.admin-table').getByRole('button', { name: /Delete/ })).toHaveCount(0);
    // searching stays with admins unless pad_search allows it
    await expect(user.page.getByRole('searchbox', { name: 'Search pads' })).toHaveCount(0);

    // on the start page too; people who are not logged in get neither
    await user.page.goto('/');
    await expect(user.page.getByRole('link', { name: 'All pads' })).toBeVisible();
    const anon = await newUser(browser, 'Anon');
    await anon.page.goto('/');
    await expect(anon.page.getByRole('heading', { name: 'Recently opened' })).toBeVisible();
    await expect(anon.page.getByRole('link', { name: 'All pads' })).toHaveCount(0);
});

test('with pad_search "logged-in", users can search the list of all pads', async ({ browser }) => {
    writeConfig({ pad_list: 'logged-in', pad_search: 'logged-in' });
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await createPad(user.page);
    await typeInEditor(user.page, '# Searchable\n\nbutter and bread');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto')); // search looks at saved versions

    await user.page.goto('/pads');
    await user.page.getByRole('searchbox', { name: 'Search pads' }).fill('butter');
    await expect(user.page.locator('.search-snippet')).toContainText('butter and bread');
});
