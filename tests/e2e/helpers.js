import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { test as base, expect } from '@playwright/test';

export const DATA = new URL('../../dev/run/e2e-data', import.meta.url).pathname;
const CONFIG = `${DATA}/config.php`;
const BASE = `${DATA}/config.base.json`; // what dev/up created, saved before any test changes it

// all tests come from one IP, so rate limits are off except in the test that checks them
const TEST_DEFAULTS = { access: 'public-read', uploads: { mode: 'on' }, rate_limits: false };

/** The current config as an object (config.php is PHP, so PHP reads it). */
export function readConfig() {
    return JSON.parse(execFileSync('php', ['-r', 'echo json_encode(require $argv[1]);', CONFIG], { encoding: 'utf8' }));
}

/**
 * Rewrites config.php (read by the server on every request): the one dev/up created,
 * plus the test defaults, plus $changes.
 */
export function writeConfig(changes) {
    if (!existsSync(BASE)) writeFileSync(BASE, JSON.stringify(readConfig()));
    const config = JSON.parse(readFileSync(BASE, 'utf8'));
    for (const [key, value] of [...Object.entries(TEST_DEFAULTS), ...Object.entries(changes)]) {
        config[key] = typeof value === 'object' && !Array.isArray(value) ? { ...config[key], ...value } : value;
    }
    // a nowdoc keeps the JSON verbatim, whatever it contains
    writeFileSync(CONFIG, `<?php\nreturn json_decode(<<<'JSON'\n${JSON.stringify(config, null, 2)}\nJSON, true);\n`);
    return config;
}

export function resetConfig() {
    writeConfig({});
}

// Contexts made with browser.newContext() are not closed by Playwright. Left open, their Chromium
// processes pile up across tests until the container's process limit is reached, so every test
// closes the ones it opened (automatic fixture below).
const openContexts = new Set();

export const test = base.extend({
    closeContexts: [
        // eslint-disable-next-line no-empty-pattern -- Playwright needs a destructuring pattern here, even an empty one
        async ({}, use) => {
            await use();
            await Promise.all([...openContexts].map((c) => c.close().catch(() => {})));
            openContexts.clear();
        },
        { auto: true },
    ],
});
export { expect };

/** A browser context whose user already has a display name, so the join dialog asks only for what is missing. */
export async function newUser(browser, name) {
    const context = await browser.newContext();
    openContexts.add(context);
    context.on('close', () => openContexts.delete(context));
    await context.addInitScript((n) => localStorage.setItem('phpad.name', JSON.stringify(n)), name);
    const page = await context.newPage();
    return { context, page };
}

export async function login(page, password) {
    await page.goto('/');
    const status = await page.evaluate(async (pw) => {
        const res = await fetch('/api/login', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ password: pw }),
        });
        return res.status;
    }, password);
    expect(status).toBe(200);
}

export async function createPad(page) {
    await page.goto('/');
    await page.getByRole('button', { name: 'New pad' }).click();
    await expect(page).toHaveURL(/\/p\/[A-Za-z0-9_-]{22}$/);
    await expect(page.locator('.cm-content')).toBeVisible();
    return new URL(page.url()).pathname;
}

export async function typeInEditor(page, text) {
    await page.locator('.cm-content').click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.type(text);
}

export const editorText = (page) => page.locator('.cm-content');

const RUN = new URL('../../dev/run', import.meta.url).pathname;
const nginxArgs = ['-p', RUN, '-c', `${RUN}/nginx.conf`, '-e', `${RUN}/nginx-error.log`];

/** Stops nginx (and with it nchan and every live connection and buffered message). */
export async function stopNginx() {
    execFileSync('nginx', [...nginxArgs, '-s', 'stop']);
    for (let i = 0; i < 50 && existsSync(`${RUN}/nginx.pid`); i++) await new Promise((r) => setTimeout(r, 100));
}

export function startNginx() {
    if (!existsSync(`${RUN}/nginx.pid`)) execFileSync('nginx', nginxArgs);
}

const PORT = Number(process.env.PHPAD_E2E_PORT || 8181);

function fpmRunning() {
    try {
        return execFileSync('pgrep', ['-f', `${RUN}/php-fpm.conf`], { encoding: 'utf8' }).trim() !== '';
    } catch {
        return false; // pgrep exits with 1 when nothing matches
    }
}

/**
 * Stops the whole stack (nginx and PHP-FPM, with APCu and its write buffer) and starts it again on the same
 * data. Like an operator who follows docs/operations.md: first a request with X-Phpad-Flush, so edits still
 * waiting in memory are written, unless $flush is false.
 */
export async function restartServer({ flush = true } = {}) {
    if (flush) {
        const res = await fetch(`http://localhost:${PORT}/api/me`, { headers: { 'X-Phpad-Flush': '1' } });
        expect(res.status).toBe(200);
    }
    execFileSync(new URL('../../dev/down', import.meta.url).pathname);
    // the old processes must be gone before new ones take the port and the socket
    for (let i = 0; i < 100; i++) {
        const up = await fetch(`http://localhost:${PORT}/api/me`).then(
            () => true,
            () => false,
        );
        if (!up && !fpmRunning()) break;
        await new Promise((r) => setTimeout(r, 100));
    }
    execFileSync(new URL('../../dev/up', import.meta.url).pathname, {
        stdio: 'ignore',
        env: { ...process.env, PHPAD_DEV_PORT: String(PORT), PHPAD_DEV_DATA: DATA },
    });
}
