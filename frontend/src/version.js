// Reload after a deploy or a config change. Every API response carries X-Phpad-Version (a fingerprint
// of the frontend build and config.php); when it differs from the version this page started with,
// the page reloads, but only once nothing typed is still on its way to the server.

import { toast } from './dom.js';
import { noteStyle } from './sitestyle.js';

const CHECK_EVERY = 60_000; // pages without other traffic ask this often; open pads talk every 15 s anyway

let known = null;
let reloading = false;
let isBusy = () => false;

/** The current view tells whether reloading now would lose something (unsent edits). */
export function setBusyCheck(check) {
    isBusy = check ?? (() => false);
}

export function noteVersion(version) {
    if (!version || reloading) return;
    if (known === null) known = version;
    else if (version !== known) reloadSoon();
}

function reloadSoon() {
    reloading = true;
    toast('phPad was updated. Reloading…');
    const attempt = () => (isBusy() ? setTimeout(attempt, 300) : location.reload());
    setTimeout(attempt, 1500);
}

export function watchVersion() {
    setInterval(() => {
        fetch('/api/me', { cache: 'no-store', credentials: 'same-origin' })
            .then((res) => {
                noteVersion(res.headers.get('X-Phpad-Version'));
                noteStyle(res.headers.get('X-Phpad-Style'));
            })
            .catch(() => {});
    }, CHECK_EVERY);
}
