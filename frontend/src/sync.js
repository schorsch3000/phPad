// Keeps a Yjs document in sync with the server.
//
// Browser -> server: batched Yjs updates and awareness (cursor) messages as POSTs.
// Server -> browser: nchan EventSource on /events/pad/<id>.
// The server stores updates in SQLite and never interprets them; Yjs merges in the browser,
// so duplicates and out-of-order delivery (nchan replays on reconnect) are harmless.

import * as Y from 'yjs';
import * as awarenessProtocol from 'y-protocols/awareness';
import { api, clientId, fromBase64, toBase64 } from './api.js';

const REMOTE = 'remote';

/**
 * Applies an update from the server; one that Yjs cannot apply is skipped (and logged) instead of
 * breaking the load or the live view. The server refuses malformed updates (app/src/YjsUpdate.php), but
 * a well-formed update can still be one Yjs rejects, and older data was never checked.
 */
function applySafely(doc, update, origin) {
    try {
        Y.applyUpdate(doc, update, origin);
        return true;
    } catch (err) {
        console.warn('phPad: skipped an update Yjs could not apply', err);
        return false;
    }
}
const SEND_DELAY = 250; // ms to collect keystrokes into one POST, unless the server says otherwise (send_delay_ms)
// Cursor updates are throttled, not debounced: while someone types they go out steadily, at most
// every 250 ms, and always with the latest position (so a pause never leaves a stale cursor).
const AWARENESS_INTERVAL = 250;
const RESTORE_SPREAD = 5_000; // ms; see restoreServerState()
// A publish that failed while the live connection stayed up would otherwise go unnoticed until the next
// reconnect: open tabs ask for anything they missed this often (usually an empty answer).
const RECONCILE_EVERY = 60_000;
const CHECKPOINT_IDLE = 60_000; // checkpoint after this much quiet time following local edits
const CHECKPOINT_MAX = 300_000; // ... or at the latest this long after the first unsaved edit
// Bursts are sent as single keystrokes with their timing, so others can replay them as typed.
// Larger or longer bursts (a big edit, everything typed while offline) are sent merged, in one step.
const MAX_STEPS = 100; // the server accepts at most this many per POST
const MAX_REPLAY_SPAN = 3_000; // ms; the server accepts offsets up to 5000
const MAX_REPLAY_LAG = 500; // ms; when replays fall further behind than this, catch up at once

export class PadSync extends EventTarget {
    /**
     * @param {string} padId
     * @param {{canWrite: boolean}} options
     */
    constructor(padId, { canWrite, sendDelay = SEND_DELAY }) {
        super();
        this.padId = padId;
        this.canWrite = canWrite;
        this.sendDelay = sendDelay;
        this.doc = new Y.Doc();
        this.text = this.doc.getText('md');
        this.awareness = new awarenessProtocol.Awareness(this.doc);
        this.title = ''; // set by the pad view from the text; the server's copy can lag behind
        this.status = 'connecting'; // connecting | synced | sending | offline | deleted
        this.lastCheckpointAt = null;

        /** Highest sequence number up to which this tab has every update of the pad. */
        this.syncedSeq = null;
        this.loaded = false;
        this.liveQueue = [];

        this.pending = []; // local updates not yet sent: {update, at}
        this.sendTimer = null;
        this.replayEnd = new Map(); // per remote tab: when its last scheduled step will be applied
        this.sending = false;
        this.retryDelay = 1000;

        this.dirtySince = null;
        this.checkpointTimer = null;

        this.doc.on('update', (update, origin) => {
            if (origin === REMOTE || !this.canWrite) return;
            this.pending.push({ update, at: performance.now() });
            this.dirtySince ??= Date.now();
            this.scheduleSend();
            this.scheduleCheckpoint();
        });

        this.awarenessTimer = null;
        this.awarenessSentAt = 0;
        this.awareness.on('update', ({ added, updated, removed }, origin) => {
            if (origin !== 'local') return;
            if (added.length + updated.length + removed.length === 0) return;
            if (this.awarenessTimer) return; // a send is scheduled; it will carry this change too
            const wait = Math.max(0, this.awarenessSentAt + AWARENESS_INTERVAL - performance.now());
            this.awarenessTimer = setTimeout(() => this.sendAwareness(), wait);
        });
        this.awareness.on('change', () => this.emit('presence'));
    }

    emit(type) {
        this.dispatchEvent(new Event(type));
    }

    setStatus(status) {
        if (this.status === 'deleted') return;
        this.status = status;
        this.emit('status');
    }

    connect() {
        // Connect first, then load: live messages that arrive meanwhile are queued and applied after the load.
        this.events = new EventSource(`/events/pad/${this.padId}`);
        // a reconnect (the tab was loaded before) may follow a server that lost recent edits: give them back
        this.events.onopen = () => this.catchUp({ reconnect: this.loaded });
        this.events.onmessage = (e) => {
            const msg = JSON.parse(e.data);
            if (this.loaded) this.handle(msg);
            else this.liveQueue.push(msg);
        };
        this.events.onerror = () => {
            if (this.events.readyState === EventSource.OPEN) return;
            this.setStatus('offline');
            // The live connection of a pad that does not exist (deleted, or a wrong link) fails with 404,
            // which EventSource does not report; it retries forever and onopen, which loads, never runs.
            // So ask the API whether the pad is there, at most every 10 s.
            if (Date.now() - (this.existsCheckedAt ?? 0) < 10_000) return;
            this.existsCheckedAt = Date.now();
            // after= the highest possible number: an empty answer if the pad exists, 404 if not
            api(`/api/pads/${this.padId}?after=${Number.MAX_SAFE_INTEGER}`).catch((err) => {
                if (err.status === 404) this.markDeleted();
            });
        };
        window.addEventListener('online', () => this.catchUp());

        this.reconcileEvery = RECONCILE_EVERY; // tests shorten it
        this.lastCatchUp = Date.now();
        this.reconcileTimer = setInterval(() => {
            if (this.loaded && this.status === 'synced' && Date.now() - this.lastCatchUp >= this.reconcileEvery)
                this.catchUp();
        }, 1000);
    }

    disconnect() {
        clearInterval(this.reconcileTimer);
        this.leave();
        this.events?.close();
        this.awareness.destroy();
    }

    /**
     * Hides this tab's cursor from the others while the user stays listed as online (tab in the background).
     * y-codemirror keeps the cursor on blur on purpose and sets it again once the editor has focus.
     */
    hideCursor() {
        if (this.status === 'deleted' || this.awareness.getLocalState()?.cursor == null) return;
        this.awareness.setLocalStateField('cursor', null);
        this.sendAwareness();
    }

    /** Tells the others right away that this tab is gone, so its cursor disappears (instead of after 30 s). */
    leave() {
        if (this.status === 'deleted' || !this.awareness.getLocalState()) return;
        this.awareness.setLocalState(null);
        clearTimeout(this.awarenessTimer); // setLocalState scheduled a normal send; this one replaces it
        this.awarenessTimer = null;
        const update = awarenessProtocol.encodeAwarenessUpdate(this.awareness, [this.doc.clientID]);
        api(`/api/pads/${this.padId}/awareness`, {
            method: 'POST',
            json: { data: toBase64(update) },
            keepalive: true,
        }).catch(() => {});
    }

    /** True while local edits have not reached the server yet. */
    hasUnsavedChanges() {
        if (this.forbidden) return false;
        return this.pending.length > 0 || this.sending || this.sendTimer !== null;
    }

    /** Loads everything newer than what this tab has (all of it on the first call). Runs on every (re)connect. */
    async catchUp({ reconnect = false } = {}) {
        this.lastCatchUp = Date.now();
        try {
            const after = this.syncedSeq === null ? '' : `?after=${this.syncedSeq}`;
            const data = await api(`/api/pads/${this.padId}${after}`);
            this.applyLoad(data);
            const queued = this.liveQueue;
            this.liveQueue = [];
            this.loaded = true;
            queued.forEach((msg) => this.handle(msg));
            this.setStatus(this.pending.length ? 'sending' : 'synced');
            if (after === '') {
                this.emit('loaded');
                this.sendAwareness(); // announce ourselves; others answer with theirs
            }
            // after a server restart every tab reconnects at once: spread the full loads out, and a tab that
            // comes later finds what an earlier one gave back and sends nothing
            if (reconnect) setTimeout(() => this.restoreServerState().catch(() => {}), Math.random() * RESTORE_SPREAD);
        } catch (err) {
            if (err.status === 404) this.markDeleted();
            else this.setStatus('offline');
        }
    }

    /**
     * Sends the server what this tab has and the server does not. The server confirms an edit before it
     * is on disk for good (the write buffer keeps it in memory for a moment, SQLite in the page cache), so
     * a crash or power cut can lose edits that every open tab still has. After a reconnect, the tab loads
     * the server's full state into a scratch document and, if its own document has more, sends the
     * difference as a normal update. Several tabs sending the same is harmless: Yjs ignores duplicates.
     */
    async restoreServerState() {
        if (!this.canWrite || this.status === 'deleted') return;
        const server = new Y.Doc();
        try {
            const data = await api(`/api/pads/${this.padId}`);
            if (data.checkpoint) applySafely(server, fromBase64(data.checkpoint.state));
            for (const u of data.updates) applySafely(server, fromBase64(u.data));
            const missing = Y.encodeStateAsUpdate(this.doc, Y.encodeStateVector(server));
            // the difference always carries the whole delete set; it matters only if it changes the text
            const before = server.getText('md').toString();
            Y.applyUpdate(server, missing);
            if (server.getText('md').toString() === before) return;
            this.pending.push({ update: missing, at: performance.now() });
            this.dirtySince ??= Date.now();
            this.scheduleSend();
        } finally {
            server.destroy();
        }
    }

    applyLoad(data) {
        let seq = this.syncedSeq ?? 0;
        if (data.checkpoint) {
            applySafely(this.doc, fromBase64(data.checkpoint.state), REMOTE);
            seq = Math.max(seq, data.checkpoint.upto_seq);
        }
        for (const u of data.updates) {
            applySafely(this.doc, fromBase64(u.data), REMOTE);
            seq = Math.max(seq, u.seq);
        }
        this.syncedSeq = seq;
    }

    handle(msg) {
        switch (msg.type) {
            case 'update':
                if (msg.client !== clientId) {
                    this.replay(msg.client, msg.steps);
                    this.emit('remote-edit'); // someone else is typing (the pad view shows it in the tab title)
                }
                break;
            case 'update-ref': // too large for nchan, fetch it
                if (msg.client !== clientId) this.catchUp();
                break;
            case 'awareness': {
                if (msg.client === clientId) break;
                const before = this.awareness.getStates().size;
                try {
                    awarenessProtocol.applyAwarenessUpdate(this.awareness, fromBase64(msg.data), REMOTE);
                } catch {
                    break; // a broken cursor update: ignore it
                }
                // someone new: tell them who we are, so they see our cursor without waiting for the renewal
                if (this.awareness.getStates().size > before) this.sendAwareness();
                break;
            }
            case 'checkpoint':
                this.lastCheckpointAt = Date.now();
                this.emit('checkpoint');
                break;
            case 'deleted':
                this.markDeleted();
                break;
        }
    }

    markDeleted() {
        this.setStatus('deleted');
        this.events?.close();
    }

    /**
     * Applies another tab's keystrokes with their original timing, so the text appears as it was typed
     * instead of in jumps. This only changes when the steps are applied: Yjs merges them the same way
     * in any order, and a catch-up load that brings the same updates earlier is harmless.
     */
    replay(client, steps) {
        const now = performance.now();
        let start = Math.max(now, this.replayEnd.get(client) ?? 0);
        if (start - now > MAX_REPLAY_LAG) start = now; // fallen behind: don't let the delay grow
        for (const step of steps) {
            const update = fromBase64(step.u);
            const at = start + step.t;
            if (at - now < 4) applySafely(this.doc, update, REMOTE);
            else setTimeout(() => applySafely(this.doc, update, REMOTE), at - now);
        }
        this.replayEnd.set(client, start + steps[steps.length - 1].t);
    }

    scheduleSend() {
        if (this.sendTimer || this.sending) return;
        this.setStatus('sending');
        this.sendTimer = setTimeout(() => {
            this.sendTimer = null;
            this.flush();
        }, this.sendDelay);
    }

    async flush() {
        if (this.sending || this.pending.length === 0) return;
        this.sending = true;
        const batch = this.pending;
        this.pending = [];
        const first = batch[0].at;
        const span = batch[batch.length - 1].at - first;
        const steps =
            batch.length > MAX_STEPS || span > MAX_REPLAY_SPAN
                ? [{ t: 0, u: toBase64(Y.mergeUpdates(batch.map((p) => p.update))) }]
                : batch.map((p) => ({ t: Math.round(p.at - first), u: toBase64(p.update) }));
        try {
            await api(`/api/pads/${this.padId}/updates`, { method: 'POST', json: { steps } });
            this.retryDelay = 1000;
            this.sending = false;
            if (this.pending.length) this.scheduleSend();
            else this.setStatus('synced');
        } catch (err) {
            this.pending = batch.concat(this.pending);
            this.sending = false;
            if (err.status === 404) return this.markDeleted();
            if (err.status === 401 || err.status === 403) {
                // no longer allowed to edit (password removed, access changed): these edits cannot be
                // saved, so they must not hold back the reload that follows such a config change
                this.forbidden = true;
                this.setStatus('offline');
                return;
            }
            if (err.status === 503) {
                // the server is busy (database lock): nothing is wrong, try again soon
                this.setStatus('sending');
                setTimeout(() => this.flush(), 300 + Math.random() * 700);
                return;
            }
            this.setStatus('offline');
            setTimeout(() => this.flush(), this.retryDelay);
            this.retryDelay = Math.min(this.retryDelay * 2, 30_000);
        }
    }

    async sendAwareness() {
        clearTimeout(this.awarenessTimer);
        this.awarenessTimer = null;
        this.awarenessSentAt = performance.now();
        if (this.status === 'deleted' || !this.awareness.getLocalState()) return;
        const update = awarenessProtocol.encodeAwarenessUpdate(this.awareness, [this.doc.clientID]);
        try {
            await api(`/api/pads/${this.padId}/awareness`, { method: 'POST', json: { data: toBase64(update) } });
        } catch {
            // cursors are best effort; the next renewal (every 15 s) tries again
        }
    }

    scheduleCheckpoint() {
        clearTimeout(this.checkpointTimer);
        const wait = Math.max(0, Math.min(CHECKPOINT_IDLE, this.dirtySince + CHECKPOINT_MAX - Date.now()));
        this.checkpointTimer = setTimeout(() => this.checkpoint('auto'), wait);
    }

    /** Stores the whole document as a history checkpoint; the server then drops the updates it covers. */
    async checkpoint(kind) {
        if (!this.canWrite || this.status === 'deleted') return;
        try {
            await this.flushNow();
            // make sure this tab has every update up to syncedSeq, so the checkpoint really covers them
            this.applyLoad(await api(`/api/pads/${this.padId}?after=${this.syncedSeq ?? 0}`));
            await api(`/api/pads/${this.padId}/checkpoints`, {
                method: 'POST',
                json: {
                    upto_seq: this.syncedSeq ?? 0,
                    state: toBase64(Y.encodeStateAsUpdate(this.doc)),
                    text: this.text.toString(),
                    kind,
                },
            });
            this.dirtySince = null;
        } catch (err) {
            if (err.status !== 409) this.scheduleCheckpoint(); // 409: someone else saved a newer one, fine
        }
    }

    async flushNow() {
        clearTimeout(this.sendTimer);
        this.sendTimer = null;
        while (this.sending) await new Promise((r) => setTimeout(r, 20));
        await this.flush();
        if (this.pending.length) throw new Error('unsent changes');
    }

    /** Turns the current text into $text as one normal edit, so everyone connected sees it. */
    restore(text) {
        const current = this.text.toString();
        let start = 0;
        while (start < current.length && start < text.length && current[start] === text[start]) start++;
        let end = 0;
        while (
            end < current.length - start &&
            end < text.length - start &&
            current[current.length - 1 - end] === text[text.length - 1 - end]
        )
            end++;
        this.doc.transact(() => {
            this.text.delete(start, current.length - start - end);
            this.text.insert(start, text.slice(start, text.length - end));
        });
        this.dirtySince ??= Date.now();
        return this.checkpoint('restore');
    }
}
