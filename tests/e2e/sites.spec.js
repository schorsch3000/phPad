// The user's own list of other sites: localhost and 127.0.0.1 are two origins of the same server, so each
// has its own localStorage like two sites would.
import { PORT } from '../../playwright.config.js';
import { expect, newUser, resetConfig, test } from './helpers.js';

test.beforeEach(resetConfig);

const A = `http://localhost:${PORT}`;
const B = `http://127.0.0.1:${PORT}`;

test('the list of sites goes along when switching, and only this browser has it', async ({ browser }) => {
    const { page } = await newUser(browser, 'User');
    const requests = [];
    page.on('request', (r) => requests.push(r.url()));
    await page.goto(`${A}/`);
    await expect(page.getByRole('button', { name: 'Switch site' })).toHaveCount(0);
    await page.getByRole('link', { name: 'Other sites' }).click();
    await expect(page).toHaveURL(`${A}/sites`);

    await page.getByLabel('Address').fill(`http://127.0.0.1:${PORT}/p/whatever`);
    await page.getByLabel('Name (optional)').fill('Second site');
    await page.getByRole('button', { name: 'Add' }).click();
    await page.getByLabel('Address').fill('notes.example.org');
    await page.getByRole('button', { name: 'Add' }).click();
    await page.getByLabel('Address').fill(A);
    await page.getByRole('button', { name: 'Add' }).click();
    await expect(page.getByRole('alert')).toHaveText('That is this site.');
    await expect(page.locator('.sites li')).toHaveText(['notes.example.org', /Second site/]);

    // switching: B asks once, since the list is new there, and the list leaves the address bar at once
    await page.goto(`${A}/`);
    await page.getByRole('button', { name: 'Switch site' }).click();
    await page.getByRole('menuitem', { name: 'Second site' }).click();
    const dialog = page.getByRole('dialog', { name: 'Take this list of sites?' });
    await expect(dialog).toContainText('notes.example.org');
    await expect(page).toHaveURL(`${B}/`);
    await dialog.getByRole('button', { name: 'Take the list' }).click();
    await page.getByRole('button', { name: 'Switch site' }).click();
    await expect(page.getByRole('menuitem')).toHaveText([A, 'notes.example.org']);

    // removed on B, gone on A after switching back, without a question (the list carries A's key)
    await page.keyboard.press('Escape');
    await page.getByRole('link', { name: 'Other sites' }).click();
    await page.getByRole('button', { name: 'Remove notes.example.org' }).click();
    await page.goto(`${B}/`);
    await page.getByRole('button', { name: 'Switch site' }).click();
    await page.getByRole('menuitem', { name: A }).click();
    await expect(page).toHaveURL(`${A}/`);
    await page.getByRole('button', { name: 'Switch site' }).click();
    await expect(page.getByRole('menuitem')).toHaveText(['Second site']);
    await expect(page.getByRole('dialog')).toHaveCount(0);

    // no request ever carried the list, and nothing is left in the history entry
    expect(requests.filter((url) => url.includes('sites=') || url.includes('example.org'))).toEqual([]);
    expect(page.url()).toBe(`${A}/`);
});

test('a list from a link someone else made is taken only when confirmed', async ({ browser }) => {
    const { page } = await newUser(browser, 'User');
    await page.goto(`${B}/sites`);
    await page.getByLabel('Address').fill('mine.example.org');
    await page.getByRole('button', { name: 'Add' }).click();

    // a list made in another browser (another key), caught on its way to B before the page takes it out
    const other = await newUser(browser, 'Other');
    await other.page.addInitScript(() => (window.firstHash = location.hash));
    await other.page.goto(`${A}/sites`);
    await other.page.getByLabel('Address').fill(B);
    await other.page.getByRole('button', { name: 'Add' }).click();
    await other.page.getByLabel('Address').fill('evil.example.org');
    await other.page.getByLabel('Name (optional)').fill('Company pad');
    await other.page.getByRole('button', { name: 'Add' }).click();
    await other.page.getByRole('link', { name: '127.0.0.1' }).click();
    await expect(other.page).toHaveURL(`${B}/`);
    const hash = await other.page.evaluate(() => window.firstHash);
    expect(hash).toMatch(/^#sites=[A-Za-z0-9_-]+$/);

    await page.goto(`${B}/${hash}`);
    const dialog = page.getByRole('dialog', { name: 'Take this list of sites?' });
    await expect(dialog.locator('li', { hasText: 'Company pad' })).toContainText('new');
    await dialog.getByRole('button', { name: 'Ignore' }).click();
    await page.getByRole('button', { name: 'Switch site' }).click();
    await expect(page.getByRole('menuitem')).toHaveText(['mine.example.org']);
    expect(page.url()).toBe(`${B}/`);
});
