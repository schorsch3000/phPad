// What a tab sends the server after a reconnect, so edits the server lost come back (see
// PadSync.restoreServerState() in sync.js). Separate from sync.js so tests/js can run it without a browser.

import * as Y from 'yjs';

/**
 * The part of $doc that $server lacks, as an update worth sending, or null if there is nothing to send.
 * $server is a scratch copy of the server's state; the update is applied to it.
 *
 * The difference always carries the whole delete set of $doc, so it is never empty by itself: sending it
 * after every reconnect would make every tab send something. It is sent if it changes the server's Yjs
 * state, its snapshot (which items exist and which are deleted), not only if it changes the text: an
 * insertion and its deletion that the server both lost leave the text as it is, but without them a tab
 * that still has only the insertion would bring the deleted text back for good (ticket 074b51c,
 * tests/js/recovery.test.mjs).
 */
export function missingOnServer(doc, server) {
    const missing = Y.encodeStateAsUpdate(doc, Y.encodeStateVector(server));
    const before = Y.snapshot(server);
    Y.applyUpdate(server, missing);
    return Y.equalSnapshots(before, Y.snapshot(server)) ? null : missing;
}
