import { createPad, expect, login, newUser, resetConfig, test, typeInEditor } from './helpers.js';

test.beforeEach(resetConfig);

test('admins list all pads and delete one; people on it see that it is gone', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    const path = await createPad(user.page);
    await typeInEditor(user.page, '# To be deleted');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto')); // stores the title on the server

    // normal users have no admin controls and the API refuses them
    await expect(user.page.getByRole('button', { name: 'Admin ▾' })).toHaveCount(0);
    const status = await user.page.evaluate(async () => (await fetch('/api/admin/pads')).status);
    expect(status).toBe(403);

    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    await admin.page.goto('/');
    await admin.page.getByRole('button', { name: 'All pads' }).click();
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
