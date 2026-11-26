import { execFileSync } from 'node:child_process';
import { rmSync } from 'node:fs';
import { DATA, resetConfig } from './helpers.js';

export default function globalSetup() {
    rmSync(DATA, { recursive: true, force: true });
    execFileSync('dev/up', {
        stdio: 'inherit',
        env: { ...process.env, PHPAD_DEV_PORT: String(process.env.PHPAD_E2E_PORT || 8181), PHPAD_DEV_DATA: DATA },
    });
    resetConfig();
}
