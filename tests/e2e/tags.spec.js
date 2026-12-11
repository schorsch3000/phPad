import { createPad, expect, login, newUser, resetConfig, test, typeInEditor, writeConfig } from './helpers.js';

test.beforeEach(resetConfig);

test('editors tag pads, the start page lists the tags, and a tag lists its pads', async ({ browser }) => {
    writeConfig({ tags: 'editors', pad_list: 'logged-in' });
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    const path = await createPad(user.page);
    await typeInEditor(user.page, '# Weekly');
    await user.page.evaluate(() => window.phpadSync.checkpoint('auto')); // stores the title on the server

    // someone else on the pad sees the tag arrive
    const other = await newUser(browser, 'Other');
    await login(other.page, 'user');
    await other.page.goto(path);
    await expect(other.page.locator('.cm-content')).toBeVisible();

    const input = user.page.getByRole('combobox', { name: 'Add a tag' });
    await input.fill('  Team  Meeting ');
    await expect(user.page.getByText('Enter creates the new tag "team meeting"')).toBeVisible();
    await input.press('Enter');
    await expect(user.page.locator('.pad-tags').getByRole('link', { name: 'team meeting' })).toBeVisible();
    await expect(other.page.locator('.pad-tags').getByRole('link', { name: 'team meeting' })).toBeVisible();

    // the start page: the tag with its number of pads, leading to its list
    await user.page.goto('/');
    await user.page
        .locator('.home-tags')
        .getByRole('link', { name: /team meeting/ })
        .click();
    await expect(user.page).toHaveURL(/\/pads\?tag=team\+meeting$/);
    await expect(user.page.getByRole('heading', { name: 'Pads tagged team meeting' })).toBeVisible();
    await expect(user.page.locator('.admin-table tbody tr')).toHaveCount(1);
    await expect(user.page.locator('.admin-table tbody tr')).toContainText('Weekly');

    // a new pad with the tag, from the list
    await user.page.getByRole('button', { name: 'New pad tagged team meeting' }).click();
    await expect(user.page).toHaveURL(/\/p\/[A-Za-z0-9_-]{22}$/);
    await expect(user.page.locator('.pad-tags').getByRole('link', { name: 'team meeting' })).toBeVisible();
    await user.page.goBack();
    await expect(user.page.locator('.admin-table tbody tr')).toHaveCount(2);

    // removing it again
    await user.page.goto(path);
    await user.page.getByRole('button', { name: 'Remove tag team meeting' }).click();
    await expect(user.page.locator('.pad-tags .tag')).toHaveCount(0);
    await expect(other.page.locator('.pad-tags .tag')).toHaveCount(0);
});

test('with tags "admins", users see tags but only admins set them; readers see none', async ({ browser }) => {
    writeConfig({ tags: 'admins', pad_list: 'everyone' });
    const admin = await newUser(browser, 'Admin');
    await login(admin.page, 'admin');
    const path = await createPad(admin.page);
    const input = admin.page.getByRole('combobox', { name: 'Add a tag' });
    await input.fill('draft');
    await input.press('Enter');
    await expect(admin.page.locator('.pad-tags').getByRole('link', { name: 'draft' })).toBeVisible();

    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await user.page.goto(path);
    await expect(user.page.locator('.pad-tags').getByRole('link', { name: 'draft' })).toBeVisible();
    await expect(user.page.getByRole('combobox', { name: 'Add a tag' })).toHaveCount(0);
    await expect(user.page.getByRole('button', { name: /Remove tag/ })).toHaveCount(0);

    // readers may list (pad_list everyone) but not edit (public-read): no tags anywhere
    const reader = await newUser(browser, 'Reader');
    await reader.page.goto(path);
    await expect(reader.page.locator('.cm-content')).toBeVisible();
    await expect(reader.page.locator('.pad-tags')).toHaveCount(0);
    await reader.page.goto('/');
    await expect(reader.page.locator('.home-tags')).toHaveCount(0);

    // admins rename (or merge) a tag on every pad
    // with two tags selected there is nothing to rename (and no stray text where the button was)
    await admin.page.goto('/pads?tag=draft&tag=other');
    await expect(admin.page.getByRole('button', { name: 'Show all pads' })).toBeVisible();
    await expect(admin.page.getByRole('button', { name: 'Rename or merge tag…' })).toHaveCount(0);
    await expect(admin.page.locator('.home-main')).not.toContainText('false');

    await admin.page.goto('/pads?tag=draft');
    admin.page.once('dialog', (d) => d.accept('Final'));
    await admin.page.getByRole('button', { name: 'Rename or merge tag…' }).click();
    await expect(admin.page).toHaveURL(/\/pads\?tag=final$/);
    await expect(admin.page.locator('.admin-table tbody tr')).toHaveCount(1);
});

test('with tags off, nothing shows them', async ({ browser }) => {
    writeConfig({ pad_list: 'logged-in' });
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await createPad(user.page);
    await expect(user.page.locator('.cm-content')).toBeVisible();
    await expect(user.page.locator('.pad-tags')).toHaveCount(0);
    await user.page.goto('/');
    await expect(user.page.getByRole('link', { name: 'All pads' })).toBeVisible();
    await expect(user.page.locator('.home-tags')).toHaveCount(0);
});
