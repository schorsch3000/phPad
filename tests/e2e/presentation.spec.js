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

test('speaker notes and the speaker view; ---- also starts a slide', async ({ browser }) => {
    const presenter = await newUser(browser, 'Presenter');
    await login(presenter.page, 'user');
    await createPad(presenter.page);
    await presenter.page.evaluate(() =>
        window.phpadSync.text.insert(0, '# One\n\nNote: say hello first\n\n----\n\n# Two\n\n---\n\n# Three\n'),
    );
    await expect(presenter.page.locator('.status')).toContainText('Synced');
    await presenter.page.getByRole('button', { name: 'Present', exact: true }).click();
    await expect(presenter.page.locator('.slide h1')).toHaveText('One');
    await expect(presenter.page.locator('.counter')).toHaveText('1 / 3');
    await expect(presenter.page.locator('.stage')).not.toContainText('say hello'); // notes are not on the slide

    const viewer = await newUser(browser, 'Viewer');
    await viewer.page.goto(presenter.page.url());
    await expect(viewer.page.locator('.slide h1')).toHaveText('One');
    await expect(viewer.page.getByRole('button', { name: 'Speaker view' })).toHaveCount(0);
    await expect(viewer.page.getByText('say hello')).toHaveCount(0);

    const [speaker] = await Promise.all([
        presenter.context.waitForEvent('page'),
        presenter.page.getByRole('button', { name: 'Speaker view' }).click(),
    ]);
    await expect(speaker.locator('.speaker-notes')).toContainText('say hello first');
    await expect(speaker.locator('.speaker-next h1')).toHaveText('Two');

    // the speaker view controls the presentation: the slides window and the viewers follow
    await speaker.keyboard.press('ArrowRight');
    await expect(speaker.locator('.stage .slide h1')).toHaveText('Two');
    await expect(presenter.page.locator('.slide h1')).toHaveText('Two');
    await expect(viewer.page.locator('.slide h1')).toHaveText('Two');
    await expect(speaker.locator('.speaker-notes')).toContainText('No notes');
    // and the other way round
    await presenter.page.keyboard.press('ArrowRight');
    await expect(speaker.locator('.stage .slide h1')).toHaveText('Three');
    await expect(speaker.locator('.speaker-next')).toContainText('End of the presentation');
});
