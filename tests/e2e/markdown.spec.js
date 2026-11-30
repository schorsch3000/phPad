import { createPad, expect, login, newUser, resetConfig, test, typeInEditor } from './helpers.js';

test.beforeEach(resetConfig);

test('a bare URL ends before the ~~ or _ around it', async ({ browser }) => {
    const user = await newUser(browser, 'User');
    await login(user.page, 'user');
    await createPad(user.page);
    await typeInEditor(user.page, '~~TOTP-Maschine https://trustissue.readthedocs.io~~\n\n_see https://example.com_');

    const preview = user.page.locator('.preview-pane');
    const struck = preview.locator('s a');
    await expect(struck).toHaveAttribute('href', 'https://trustissue.readthedocs.io');
    await expect(struck).toHaveText('https://trustissue.readthedocs.io');
    await expect(preview.locator('s')).toHaveText('TOTP-Maschine https://trustissue.readthedocs.io');
    await expect(preview.locator('em a')).toHaveAttribute('href', 'https://example.com');
    await expect(preview).not.toContainText('~~');
});
