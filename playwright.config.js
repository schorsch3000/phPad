// End-to-end tests against a real local stack: nginx + nchan + php-fpm, started by dev/up.
// Locally the system Chromium is used (set PHPAD_CHROMIUM to override); in CI, Playwright's own.
import { defineConfig } from '@playwright/test';
import { existsSync } from 'node:fs';

export const PORT = Number(process.env.PHPAD_E2E_PORT || 8181);
const chromium =
    process.env.PHPAD_CHROMIUM ||
    (existsSync('/usr/bin/chromium') && !process.env.CI ? '/usr/bin/chromium' : undefined);

export default defineConfig({
    testDir: 'tests/e2e',
    globalSetup: './tests/e2e/global-setup.js',
    globalTeardown: './tests/e2e/global-teardown.js',
    fullyParallel: false,
    workers: 1, // the tests share one server and sometimes change its config
    retries: process.env.CI ? 1 : 0,
    timeout: 30_000,
    expect: { timeout: 5_000 },
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: `http://localhost:${PORT}`,
        trace: 'retain-on-failure',
        launchOptions: chromium ? { executablePath: chromium } : {},
    },
});
