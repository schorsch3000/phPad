import { createPad, expect, login, newUser, resetConfig, test, typeInEditor } from './helpers.js';

test.beforeEach(resetConfig);

test('viewers follow the presenter, can browse on their own, and see the end', async ({ browser }) => {
    const presenter = await newUser(browser, 'Presenter');
    await login(presenter.page, 'user');
    await createPad(presenter.page);
    await typeInEditor(presenter.page, '# One\n\n---\n\n# Two\n\n---\n\n# Three');

    await presenter.page.getByRole('button', { name: 'Present', exact: true }).click();
    await expect(presenter.page).toHaveURL(/\/present\//);
    await expect(presenter.page.locator('.slide h1')).toHaveText('One');
    const viewerLink = presenter.page.url();

    const viewer = await newUser(browser, 'Viewer');
    await viewer.page.goto(viewerLink);
    await expect(viewer.page.locator('.slide h1')).toHaveText('One');
    const follow = viewer.page.getByLabel('Follow presenter');
    await expect(follow).toBeChecked();

    await presenter.page.keyboard.press('ArrowRight');
    await expect(presenter.page.locator('.slide h1')).toHaveText('Two');
    await expect(viewer.page.locator('.slide h1')).toHaveText('Two');

    // the viewer goes back on their own: following stops
    await viewer.page.getByRole('button', { name: 'Previous slide' }).click();
    await expect(viewer.page.locator('.slide h1')).toHaveText('One');
    await expect(follow).not.toBeChecked();
    await presenter.page.keyboard.press('ArrowRight');
    await expect(presenter.page.locator('.slide h1')).toHaveText('Three');
    await expect(viewer.page.locator('.slide h1')).toHaveText('One');

    // checking the box jumps back to the presenter
    await follow.check();
    await expect(viewer.page.locator('.slide h1')).toHaveText('Three');

    await presenter.page.getByRole('button', { name: 'End presentation' }).click();
    await expect(viewer.page.getByText('The presentation has ended')).toBeVisible();
});

test('the presentation ends about 30 seconds after the presenter closes the tab', async ({ browser }) => {
    test.setTimeout(90_000);
    const presenter = await newUser(browser, 'Presenter');
    await login(presenter.page, 'user');
    await createPad(presenter.page);
    await typeInEditor(presenter.page, '# Only slide');
    await presenter.page.getByRole('button', { name: 'Present', exact: true }).click();
    await expect(presenter.page).toHaveURL(/\/present\//);

    const viewer = await newUser(browser, 'Viewer');
    await viewer.page.goto(presenter.page.url());
    await expect(viewer.page.locator('.slide h1')).toHaveText('Only slide');

    await presenter.context.close();
    await expect(viewer.page.getByText('The presentation has ended')).toBeVisible({ timeout: 60_000 });
});
