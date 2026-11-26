import { execFileSync } from 'node:child_process';

export default function globalTeardown() {
    execFileSync('dev/down', { stdio: 'inherit' });
}
