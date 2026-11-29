// Load test for a running phPad. Simulated people behave like the browser: each keeps a real Yjs
// document and an SSE connection, puts the cursor somewhere and types a burst there (one POST per
// batch, 100 ms like the browser's SEND_DELAY or BATCH_MS, keystrokes as steps). Like the editor, it sends a cursor (awareness) update only when
// the cursor moved: typing keeps the cursor's relative position, so a burst costs one cursor update.
// Measured per stage: POST latency, the time from sending a batch until every other participant has
// it ("deliv"), the same from the batch's first keystroke ("key": what people see, since the editor
// replays a batch with its typing rhythm, every keystroke of it appears that late),
// errors, and whether all documents end equal (live, and after a catch-up like the browser's).
//
//   PHPAD_URL=https://pads.example.com PHPAD_PASSWORD=… [PHPAD_ADMIN_PASSWORD=…] node dev/loadtest.mjs [stages]
//
// stages: comma-separated "people" or "people x pads", default 5,10,20,40,80,150,150x15.
// The admin password, if given, is used to delete the test pads afterwards. BATCH_MS: the batch window
// (default 100). CHECKPOINT_MS: one person per pad saves a version (checkpoint) this often, like the
// browser does every minute or two, also while others type (default 0: off). RESULT_JSON=1: also print
// each stage's results as one JSON line.
// RESTART_AT=40 RESTART_CMD='…': run the command (e.g. restart the server) that many seconds into each
// stage while everyone keeps typing. People reconnect like the browser: live connection again, catch-up,
// then after 0–5 s send what the server lacks; unsent edits are kept and sent again. Errors until
// everyone is back count separately ("restart errors"); afterwards there must be none.

import { exec } from 'node:child_process';
import * as Y from 'yjs';
import * as awarenessProtocol from 'y-protocols/awareness';
import { missingOnServer } from '../frontend/src/recovery.js';

const BASE = (process.env.PHPAD_URL || 'http://localhost:8080').replace(/\/$/, '');
const PASSWORD = process.env.PHPAD_PASSWORD;
const ADMIN_PASSWORD = process.env.PHPAD_ADMIN_PASSWORD;
const STAGE_SECONDS = Number(process.env.STAGE_SECONDS || 60);
const STAGES = (process.argv[2] || '5,10,20,40,80,150,150x15').split(',').map((s) => {
    const [people, pads] = s.split('x').map(Number);
    return { people, pads: pads || 1 };
});
// stop before the server gets hurt
const ABORT_ERROR_RATE = 0.05;
const ABORT_P95_DELIVERY_MS = 5000;

if (!PASSWORD) {
    console.error('Set PHPAD_PASSWORD (and PHPAD_URL).');
    process.exit(1);
}

const b64 = (bytes) => Buffer.from(bytes).toString('base64');
const unb64 = (s) => new Uint8Array(Buffer.from(s, 'base64'));
const BATCH_MS = Number(process.env.BATCH_MS || 100);
const CHECKPOINT_MS = Number(process.env.CHECKPOINT_MS || 0);
const RESTART_AT = Number(process.env.RESTART_AT || 0);
const RESTART_CMD = process.env.RESTART_CMD || '';
const RESTORE_SPREAD = 5000; // like the browser (sync.js): after a reconnect, recover within 0-5 s
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const now = () => performance.now();

async function session(password) {
    const res = await fetch(`${BASE}/api/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ password }),
    });
    if (!res.ok) throw new Error(`login failed: HTTP ${res.status}`);
    const cookie = res.headers
        .getSetCookie()
        .map((c) => c.split(';')[0])
        .join('; ');
    const me = await (await fetch(`${BASE}/api/me`, { headers: { Cookie: cookie } })).json();
    return { cookie, csrf: me.csrf, role: me.role };
}

/** Collects numbers and reports percentiles. */
class Stats {
    values = [];
    add(v) {
        this.values.push(v);
    }
    pct(p) {
        if (!this.values.length) return NaN;
        const sorted = [...this.values].sort((a, b) => a - b);
        return sorted[Math.min(sorted.length - 1, Math.floor((p / 100) * sorted.length))];
    }
}

class Person {
    constructor(stage, padId, index, auth) {
        this.stage = stage;
        this.padId = padId;
        this.auth = auth;
        this.clientId = `lt${index}-${Math.random().toString(36).slice(2, 8)}`;
        this.doc = new Y.Doc();
        this.text = this.doc.getText('md');
        this.awareness = new awarenessProtocol.Awareness(this.doc);
        this.awareness.setLocalStateField('user', { name: `Load ${index}`, color: '#474a8a', colorLight: '#474a8a33' });
        this.pending = [];
        this.running = true;
        this.syncedSeq = 0; // like the browser: up to here this person has every update of the pad
        this.lastCheckpoint = now();
        this.doc.on('update', (update, origin) => {
            if (origin !== 'remote') this.pending.push({ update, at: now() });
        });
    }

    headers(extra = {}) {
        return { Cookie: this.auth.cookie, 'X-CSRF-Token': this.auth.csrf, 'X-Client-Id': this.clientId, ...extra };
    }

    async post(path, body, kind) {
        const t0 = now();
        try {
            const res = await fetch(`${BASE}${path}`, {
                method: 'POST',
                headers: this.headers({ 'Content-Type': 'application/json' }),
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            this.stage.requests++;
            if (res.status === 429) this.stage.limited[kind]++;
            else if (res.status === 503) this.stage.busy++;
            else if (!res.ok) this.stage.error(`${kind} HTTP ${res.status} ${data.error || ''}`);
            else if (kind === 'update') this.stage.postLatency.add(now() - t0);
            return res.ok ? data : null;
        } catch (err) {
            this.stage.requests++;
            this.stage.error(`${kind} ${err.cause?.code || err.message}`);
            return null;
        }
    }

    /**
     * SSE via a streaming fetch (Node has no EventSource). If the connection ends while the stage runs
     * (a server restart), it reconnects like the browser: catch-up, then recovery after 0–5 s.
     */
    async listen() {
        this.abort = new AbortController();
        const res = await fetch(`${BASE}/events/pad/${this.padId}`, {
            headers: this.headers({ Accept: 'text/event-stream' }),
            signal: this.abort.signal,
        });
        if (!res.ok) throw new Error(`subscribe failed: HTTP ${res.status}`);
        this.connected = true;
        const reader = res.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        (async () => {
            try {
                for (;;) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buffer += decoder.decode(value, { stream: true });
                    let end;
                    while ((end = buffer.indexOf('\n\n')) !== -1) {
                        const event = buffer.slice(0, end);
                        buffer = buffer.slice(end + 2);
                        const data = event
                            .split('\n')
                            .filter((l) => l.startsWith('data:'))
                            .map((l) => l.slice(5).trimStart())
                            .join('\n');
                        if (data) this.receive(JSON.parse(data));
                    }
                }
            } catch {
                // aborted at the end of the stage, or the server went away
            }
            this.connected = false;
            if (this.running) this.reconnect();
        })();
    }

    receive(msg) {
        if (msg.client === this.clientId) return;
        if (msg.type === 'update') {
            for (const step of msg.steps) Y.applyUpdate(this.doc, unb64(step.u), 'remote');
            this.stage.received.push({ key: `${msg.client}:${msg.seq}`, at: now() });
        } else if (msg.type === 'update-ref') {
            this.stage.updateRefs++;
        }
    }

    async flush() {
        if (!this.pending.length) return;
        const batch = this.pending;
        this.pending = [];
        const first = batch[0].at;
        // like the browser (sync.js): a long or big batch (retries piled up) is sent as one merged step,
        // the server accepts offsets up to 5 s only
        const span = batch[batch.length - 1].at - first;
        const steps =
            batch.length > 100 || span > 3000
                ? [{ t: 0, u: b64(Y.mergeUpdates(batch.map((p) => p.update))) }]
                : batch.map((p) => ({ t: Math.round(p.at - first), u: b64(p.update) }));
        const sentAt = now();
        const data = await this.post(`/api/pads/${this.padId}/updates`, { steps }, 'update');
        if (data) this.stage.sent.set(`${this.clientId}:${data.seq}`, { sentAt, firstKeyAt: first });
        else this.pending = batch.concat(this.pending); // like the browser: keep the edits and send them again
        // like the browser: if the cursor moved, an awareness update follows, at most every 250 ms
        if (this.cursorMoved && now() - (this.awarenessAt ?? 0) >= 250) {
            this.cursorMoved = false;
            this.awarenessAt = now();
            const update = awarenessProtocol.encodeAwarenessUpdate(this.awareness, [this.doc.clientID]);
            await this.post(`/api/pads/${this.padId}/awareness`, { data: b64(update) }, 'awareness');
        }
    }

    /** Puts the cursor at a random place, like a click; the editor sends that as an awareness update. */
    moveCursor() {
        const pos = Math.floor(Math.random() * (this.text.length + 1));
        const rel = Y.relativePositionToJSON(Y.createRelativePositionFromTypeIndex(this.text, pos));
        this.awareness.setLocalStateField('cursor', { anchor: rel, head: rel });
        this.cursorMoved = true;
        return pos;
    }

    /** Bursts of typing (about 8 characters per second) at one place, with pauses; one POST per batch (BATCH_MS). */
    async type() {
        await sleep(Math.random() * 2000);
        while (this.running) {
            const burst = 10 + Math.floor(Math.random() * 30);
            let pos = this.moveCursor();
            for (let i = 0; i < burst && this.running; i++) {
                pos = Math.min(pos, this.text.length); // others may have deleted around us (they only insert here)
                this.text.insert(pos++, 'abcdefghij'[i % 10]);
                await sleep(80 + Math.random() * 90);
                if (now() - (this.lastFlush ?? 0) >= BATCH_MS) {
                    this.lastFlush = now();
                    await this.flush();
                }
            }
            await this.flush();
            if (this.savesVersions && CHECKPOINT_MS && now() - this.lastCheckpoint >= CHECKPOINT_MS) {
                this.lastCheckpoint = now();
                await this.checkpoint();
            }
            await sleep(1000 + Math.random() * 2000);
        }
    }

    /** Sends what is still pending (retries included), like the browser does before it goes quiet. */
    async flushAll() {
        for (let i = 0; i < 10 && this.pending.length; i++) {
            await this.flush();
            if (this.pending.length) await sleep(500);
        }
    }

    async reconnect() {
        this.stage.disconnects++;
        while (this.running) {
            try {
                await this.listen();
                break;
            } catch {
                await sleep(500);
            }
        }
        if (!this.running) return;
        await this.catchUp().catch(() => {});
        await sleep(Math.random() * RESTORE_SPREAD);
        await this.recover().catch((err) => this.stage.error(`recover ${err.message}`));
        this.stage.reconnected.push(now());
    }

    /** What the browser does after a reconnect (restoreServerState()): send what the server lacks. */
    async recover() {
        const res = await fetch(`${BASE}/api/pads/${this.padId}`, { headers: this.headers() });
        if (!res.ok) throw new Error(`load HTTP ${res.status}`);
        const data = await res.json();
        const server = new Y.Doc();
        if (data.checkpoint) Y.applyUpdate(server, unb64(data.checkpoint.state));
        for (const u of data.updates) Y.applyUpdate(server, unb64(u.data));
        const missing = missingOnServer(this.doc, server);
        if (missing) {
            this.stage.recoveries++;
            this.pending.push({ update: missing, at: now() });
            await this.flush();
        }
    }

    /** A full load, like the browser's catch-up (on reconnect and every 60 s); Yjs skips what it has. */
    async catchUp() {
        const res = await fetch(`${BASE}/api/pads/${this.padId}`, { headers: this.headers() });
        if (!res.ok) return;
        this.apply(await res.json());
    }

    /** A load's checkpoint and updates; raises syncedSeq like the browser's applyLoad(). */
    apply(data) {
        if (data.checkpoint) {
            Y.applyUpdate(this.doc, unb64(data.checkpoint.state), 'remote');
            this.syncedSeq = Math.max(this.syncedSeq, data.checkpoint.upto_seq);
        }
        for (const u of data.updates) {
            Y.applyUpdate(this.doc, unb64(u.data), 'remote');
            this.syncedSeq = Math.max(this.syncedSeq, u.seq);
        }
    }

    /**
     * Saves a version like the browser (PadSync.checkpoint()): own edits first, then everything the
     * server has after syncedSeq, then this document's state and text, covering syncedSeq. The server
     * then deletes the updates it covers, while the others keep typing.
     */
    async checkpoint() {
        await this.flushAll();
        const t0 = now();
        try {
            const res = await fetch(`${BASE}/api/pads/${this.padId}?after=${this.syncedSeq}`, {
                headers: this.headers(),
            });
            if (!res.ok) throw new Error(`load HTTP ${res.status}`);
            this.apply(await res.json());
            const save = await fetch(`${BASE}/api/pads/${this.padId}/checkpoints`, {
                method: 'POST',
                headers: this.headers({ 'Content-Type': 'application/json' }),
                body: JSON.stringify({
                    upto_seq: this.syncedSeq,
                    state: b64(Y.encodeStateAsUpdate(this.doc)),
                    text: this.text.toString(),
                    kind: 'auto',
                }),
            });
            this.stage.requests += 2;
            if (save.status === 409)
                this.stage.checkpointConflicts++; // someone saved a newer one: fine
            else if (!save.ok)
                this.stage.error(`checkpoint HTTP ${save.status} ${(await save.json().catch(() => ({}))).error || ''}`);
            else this.stage.checkpointLatency.add(now() - t0);
        } catch (err) {
            this.stage.error(`checkpoint ${err.cause?.code || err.message}`);
        }
    }

    stop() {
        this.running = false;
        this.abort?.abort();
    }
}

async function runStage({ people, pads }, auth, createdPads) {
    const stage = {
        requests: 0,
        errors: [],
        limited: { update: 0, awareness: 0 },
        busy: 0,
        updateRefs: 0,
        postLatency: new Stats(),
        checkpointLatency: new Stats(),
        checkpointConflicts: 0,
        sent: new Map(),
        received: [],
        restartErrors: [],
        restarting: false,
        disconnects: 0,
        reconnected: [],
        recoveries: 0,
        /** errors while a restart is in progress are expected and counted apart */
        error(message) {
            (this.restarting ? this.restartErrors : this.errors).push(message);
        },
    };
    const padIds = [];
    for (let i = 0; i < pads; i++) {
        const res = await fetch(`${BASE}/api/pads`, {
            method: 'POST',
            headers: { Cookie: auth.cookie, 'X-CSRF-Token': auth.csrf },
        });
        if (!res.ok) throw new Error(`creating a pad failed: HTTP ${res.status}`);
        const { id } = await res.json();
        padIds.push(id);
        createdPads.push(id);
    }
    const crowd = Array.from({ length: people }, (_, i) => new Person(stage, padIds[i % pads], i, auth));
    crowd.slice(0, pads).forEach((p) => (p.savesVersions = true)); // the first person of each pad
    await Promise.all(crowd.map((p) => p.listen()));
    const started = now();
    const from = Date.now() / 1000;
    const typing = crowd.map((p) => p.type());

    // the restart: run the command; it is over once everyone has reconnected (or after 120 s)
    let restart = null;
    if (RESTART_AT && RESTART_CMD) {
        restart = (async () => {
            await sleep(RESTART_AT * 1000);
            stage.restarting = true;
            const at = now();
            const before = stage.reconnected.length;
            const output = await new Promise((resolve) =>
                exec(RESTART_CMD, (err, out, errOut) => resolve(err ? `failed: ${errOut || err.message}` : 'ok')),
            );
            const commandSeconds = (now() - at) / 1000;
            while (stage.reconnected.length - before < people && now() - at < 120_000) await sleep(200);
            const back = stage.reconnected.length - before;
            await sleep(2000);
            stage.restarting = false;
            return { output, commandSeconds, back, everyoneBackSeconds: (Math.max(...stage.reconnected) - at) / 1000 };
        })();
    }

    // abort early if things go bad (not around a restart: errors are expected there)
    let aborted = null;
    while (now() - started < STAGE_SECONDS * 1000) {
        await sleep(5000);
        if (restart) continue;
        const errorRate = stage.errors.length / Math.max(1, stage.requests);
        if (stage.requests > 50 && errorRate > ABORT_ERROR_RATE)
            aborted = `error rate ${(errorRate * 100).toFixed(1)} %`;
        const delivery = deliveryStats(stage);
        if (delivery.values.length > 50 && delivery.pct(95) > ABORT_P95_DELIVERY_MS) aborted = 'p95 delivery above 5 s';
        if (aborted) break;
    }
    const restarted = restart && (await restart);
    crowd.forEach((p) => (p.running = false));
    const to = Date.now() / 1000;
    await Promise.all(typing);
    await Promise.all(crowd.map((p) => p.flushAll()));
    await sleep(3000); // let the last messages arrive
    crowd.forEach((p) => p.stop());

    // every participant of a pad must end with the same text: live (lost live messages show here), and
    // after a catch-up like the browser's (nothing may be lost from what the server stored)
    const divergedPads = () =>
        padIds.filter((id) => new Set(crowd.filter((p) => p.padId === id).map((p) => p.text.toString())).size > 1)
            .length;
    const diverged = divergedPads();
    await Promise.all(crowd.map((p) => p.catchUp().catch(() => {})));
    const divergedAfterCatchUp = divergedPads();
    // and someone who opens the pad now: loads it from the server alone (checkpoint plus the updates after it)
    let freshDiffers = 0;
    for (const id of padIds) {
        const fresh = new Person(stage, id, 'fresh', auth);
        await fresh.catchUp();
        if (fresh.text.toString() !== crowd.find((p) => p.padId === id).text.toString()) freshDiffers++;
    }
    const seconds = (now() - started) / 1000;
    return {
        people,
        pads,
        seconds,
        stage,
        delivery: deliveryStats(stage),
        keystroke: deliveryStats(stage, 'firstKeyAt'),
        diverged,
        divergedAfterCatchUp,
        freshDiffers,
        restarted,
        aborted,
        chars: crowd[0].text.length,
        from,
        to,
    };
}

/** Time from sending a batch (or from its first keystroke) until another participant applied it (one value per receiver). */
function deliveryStats(stage, from = 'sentAt') {
    const stats = new Stats();
    for (const r of stage.received) {
        const sent = stage.sent.get(r.key);
        if (sent !== undefined) stats.add(r.at - sent[from]);
    }
    return stats;
}

const ms = (v) => (Number.isNaN(v) ? '-' : `${Math.round(v)} ms`);

async function main() {
    console.log(`phPad load test against ${BASE}, ${STAGE_SECONDS} s per stage\n`);
    const auth = await session(PASSWORD);
    const createdPads = [];
    const rows = [];
    try {
        for (const s of STAGES) {
            process.stdout.write(`stage ${s.people} people on ${s.pads} pad(s) … `);
            const r = await runStage(s, auth, createdPads);
            const updates = r.stage.postLatency.values.length;
            const row = {
                stage: `${r.people} × ${r.pads}`,
                'req/s': Math.round(r.stage.requests / r.seconds),
                'updates/s': Math.round(updates / r.seconds),
                'deliveries/s': Math.round(r.stage.received.length / r.seconds),
                'POST p50': ms(r.stage.postLatency.pct(50)),
                'POST p95': ms(r.stage.postLatency.pct(95)),
                'POST p99': ms(r.stage.postLatency.pct(99)),
                'deliv p50': ms(r.delivery.pct(50)),
                'deliv p95': ms(r.delivery.pct(95)),
                'deliv p99': ms(r.delivery.pct(99)),
                'key p50': ms(r.keystroke.pct(50)),
                'key p95': ms(r.keystroke.pct(95)),
                'key p99': ms(r.keystroke.pct(99)),
                errors: r.stage.errors.length,
                '503 busy': r.stage.busy,
                '429 awareness': r.stage.limited.awareness,
                '429 update': r.stage.limited.update,
                diverged: r.diverged,
                'diverged after catch-up': r.divergedAfterCatchUp,
                'fresh load differs': r.freshDiffers,
                ...(r.restarted && {
                    restart: r.restarted.output,
                    'restart cmd s': Math.round(r.restarted.commandSeconds * 10) / 10,
                    'back after s': Math.round(r.restarted.everyoneBackSeconds * 10) / 10,
                    'back / people': `${r.restarted.back} / ${r.people}`,
                    'restart errors': r.stage.restartErrors.length,
                    recoveries: r.stage.recoveries,
                }),
                ...(CHECKPOINT_MS && {
                    versions: r.stage.checkpointLatency.values.length,
                    'version p50': ms(r.stage.checkpointLatency.pct(50)),
                    'version p99': ms(r.stage.checkpointLatency.pct(99)),
                    'version 409': r.stage.checkpointConflicts,
                }),
            };
            rows.push(row);
            // RESULT_JSON=1: one machine-readable line per stage, with the typing window as Unix times
            // (to match with resource samples taken on the server)
            if (process.env.RESULT_JSON) console.log('RESULT ' + JSON.stringify({ ...row, from: r.from, to: r.to }));
            console.log(r.aborted ? `ABORTED (${r.aborted})` : 'done');
            if (r.stage.errors.length) {
                const counts = {};
                for (const e of r.stage.errors) counts[e] = (counts[e] || 0) + 1;
                console.log('  errors:', counts);
            }
            if (r.aborted) break;
            await sleep(5000); // let the server settle between stages
        }
    } finally {
        console.log();
        console.table(rows);
        if (ADMIN_PASSWORD && createdPads.length) {
            const admin = await session(ADMIN_PASSWORD);
            let deleted = 0;
            for (const id of createdPads) {
                const res = await fetch(`${BASE}/api/pads/${id}`, {
                    method: 'DELETE',
                    headers: { Cookie: admin.cookie, 'X-CSRF-Token': admin.csrf },
                });
                if (res.ok) deleted++;
            }
            console.log(`deleted ${deleted} of ${createdPads.length} test pads`);
        } else if (createdPads.length) {
            console.log('test pads (delete as admin under "All pads"):');
            for (const id of createdPads) console.log(`  ${BASE}/p/${id}`);
        }
    }
}

main()
    .then(() => process.exit(0)) // open keep-alive connections would keep Node running
    .catch((err) => {
        console.error(err);
        process.exit(1);
    });
