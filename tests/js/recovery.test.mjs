// Recovery after a reconnect (missingOnServer() in frontend/src/recovery.js), with Yjs only: no browser,
// no server, no timing. Each tab and the server are Y.Docs, and the tests decide exactly which updates
// reach whom, so lost writes and missed live messages happen deterministically.
//   node --test tests/js/*.test.mjs   (make test-js)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as Y from 'yjs';
import { missingOnServer } from '../../frontend/src/recovery.js';

/** A tab or the server: a Y.Doc that records the updates made on it, like the editor's. */
function replica(name, ...updates) {
    const doc = new Y.Doc();
    const made = [];
    doc.on('update', (u, origin) => origin !== 'remote' && made.push(u));
    const r = {
        name,
        doc,
        text: () => doc.getText('md').toString(),
        insert: (pos, s) => doc.getText('md').insert(pos, s),
        delete: (pos, n) => doc.getText('md').delete(pos, n),
        /** the updates made since the last call: what this tab sends */
        take: () => made.splice(0),
        receive: (...us) => us.forEach((u) => Y.applyUpdate(doc, u, 'remote')),
    };
    r.receive(...updates);
    return r;
}

/**
 * What a tab does after a reconnect (PadSync.restoreServerState()): load the server's state into a
 * scratch doc and send what the server lacks. Returns what was sent, or null.
 */
function recover(tab, server) {
    const scratch = new Y.Doc();
    Y.applyUpdate(scratch, Y.encodeStateAsUpdate(server.doc));
    const missing = missingOnServer(tab.doc, scratch);
    if (missing) server.receive(missing);
    return missing;
}

/** The catch-up after a reconnect: each tab gets everything the server has. */
function catchUp(server, ...tabs) {
    for (const tab of tabs) tab.receive(Y.encodeStateAsUpdate(server.doc));
}

/** Every tab shows the server's text, and so does a fresh client that loads the pad. */
function assertConverged(server, ...tabs) {
    const fresh = replica('a fresh client', Y.encodeStateAsUpdate(server.doc));
    for (const r of [...tabs, fresh]) assert.equal(r.text(), server.text(), `${r.name} differs from the server`);
}

/** Alice and Bob have "Hello " from the server. Returns the updates the server had before anything else. */
function setup() {
    const alice = replica('Alice');
    alice.insert(0, 'Hello ');
    const start = alice.take();
    return { start, server: replica('server', ...start), alice, bob: replica('Bob', ...start) };
}

for (const aliceFirst of [true, false]) {
    test(`an insertion and its deletion, both lost by the server, stay deleted (074b51c; ${aliceFirst ? 'Alice' : 'Bob'} recovers first)`, () => {
        const { start, server, alice, bob } = setup();
        // Alice types X: the server and Bob get it live
        alice.insert(6, 'X');
        const typed = alice.take();
        server.receive(...typed);
        bob.receive(...typed);
        // Alice deletes X: Bob misses that live message
        alice.delete(6, 1);
        alice.take();
        // the server crashes before its write buffer is written: it has lost X and its deletion
        const restarted = replica('server', ...start);

        // both tabs reconnect and send what the server lacks, then catch up
        for (const tab of aliceFirst ? [alice, bob] : [bob, alice]) recover(tab, restarted);
        catchUp(restarted, alice, bob);
        assert.equal(alice.text(), 'Hello ', 'Alice deleted X');
        assertConverged(restarted, alice, bob);
    });
}

test('a lost insertion comes back', () => {
    const { start, alice, bob } = setup();
    alice.insert(6, 'world');
    bob.receive(...alice.take());
    const restarted = replica('server', ...start);
    assert.notEqual(recover(alice, restarted), null);
    catchUp(restarted, alice, bob);
    assert.equal(restarted.text(), 'Hello world');
    assertConverged(restarted, alice, bob);
});

test('a lost deletion comes back', () => {
    const { server, alice, bob } = setup();
    alice.delete(0, 6);
    bob.receive(...alice.take()); // live; the server lost it
    assert.notEqual(recover(alice, server), null);
    catchUp(server, alice, bob);
    assert.equal(server.text(), '');
    assertConverged(server, alice, bob);
});

test('recovering again sends nothing (idempotent), and nothing missing means nothing sent', () => {
    const { start, alice } = setup();
    alice.insert(6, 'world');
    alice.take();
    const restarted = replica('server', ...start);
    assert.notEqual(recover(alice, restarted), null);
    assert.equal(recover(alice, restarted), null, 'second recovery');
    const { server, bob } = setup();
    assert.equal(recover(bob, server), null, 'a tab that has exactly the server state');
});

test('two tabs recovering at the same time converge', () => {
    const { start, alice, bob } = setup();
    alice.insert(6, 'A');
    alice.take();
    bob.insert(0, 'B');
    bob.take();
    const restarted = replica('server', ...start);
    // both compute their difference against the same server state, then both arrive
    const scratchA = new Y.Doc();
    const scratchB = new Y.Doc();
    Y.applyUpdate(scratchA, Y.encodeStateAsUpdate(restarted.doc));
    Y.applyUpdate(scratchB, Y.encodeStateAsUpdate(restarted.doc));
    const fromAlice = missingOnServer(alice.doc, scratchA);
    const fromBob = missingOnServer(bob.doc, scratchB);
    restarted.receive(fromBob, fromAlice);
    catchUp(restarted, alice, bob);
    assert.equal(restarted.text(), 'BHello A');
    assertConverged(restarted, alice, bob);
});

test('recovery keeps edits the tab has not sent yet, and edits others made meanwhile', () => {
    const { start, alice, bob } = setup();
    alice.insert(6, 'sent');
    alice.take(); // the server lost these
    const restarted = replica('server', ...start);
    bob.insert(0, '>');
    restarted.receive(...bob.take()); // Bob typed after the restart
    alice.insert(10, '!'); // and Alice has an edit not sent yet when she recovers (not at 0: two inserts at
    // the same place are ordered by Yjs's random client ids)
    recover(alice, restarted);
    catchUp(restarted, alice, bob);
    assert.equal(restarted.text(), '>Hello sent!');
    assertConverged(restarted, alice, bob);
});
