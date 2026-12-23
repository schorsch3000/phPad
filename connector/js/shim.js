// The part of the connector that runs inside goja (see internal/ydoc): the real Yjs, the same version the
// browser uses (package-lock.json), so every update the connector makes is one Yjs itself made. Go sees only
// the small API below; bytes cross as ArrayBuffers, text positions never leave JavaScript.
// Bundled by connector/js/build.mjs into internal/ydoc/yjs.js, which is committed: `go build` needs no Node.

import * as Y from 'yjs';

const docs = new Map();
let nextHandle = 1;

function doc(handle) {
    const d = docs.get(handle);
    if (!d) throw new Error(`no document ${handle}`);
    return d;
}

function bytes(u8) {
    return u8.buffer.slice(u8.byteOffset, u8.byteOffset + u8.byteLength);
}

/** A new empty document with a fresh random client id; returns its handle. */
function newDoc() {
    const handle = nextHandle++;
    docs.set(handle, new Y.Doc());
    return handle;
}

function freeDoc(handle) {
    doc(handle).destroy();
    docs.delete(handle);
}

/**
 * Applies a stored update. Like applySafely() in the browser: an update Yjs refuses is skipped, and the
 * reason returned ('' when it applied), so one broken update cannot make a pad unreadable.
 */
function apply(handle, buffer) {
    try {
        Y.applyUpdate(doc(handle), new Uint8Array(buffer));
        return '';
    } catch (err) {
        return String(err && err.message ? err.message : err);
    }
}

function text(handle) {
    return doc(handle).getText('md').toString();
}

/**
 * Applies an edit given as diff operations over the current text: [op, string] with op '=' (keep), '-'
 * (delete) or '+' (insert). Kept and deleted pieces must match the text, so an edit computed for another
 * version is refused instead of landing in the wrong place. Returns the Yjs update the edit made, or null
 * if it changed nothing.
 */
function edit(handle, ops) {
    const d = doc(handle);
    const t = d.getText('md');
    const current = t.toString();
    let pos = 0;
    for (const [op, s] of ops) {
        if (op === '+') continue;
        if (current.slice(pos, pos + s.length) !== s) throw new Error(`edit does not match the text at ${pos}`);
        pos += s.length;
    }
    if (pos !== current.length) throw new Error('edit does not cover the whole text');

    let update = null;
    const capture = (u) => {
        update = u;
    };
    d.on('update', capture);
    try {
        d.transact(() => {
            let at = 0;
            for (const [op, s] of ops) {
                if (op === '=') at += s.length;
                else if (op === '-') t.delete(at, s.length);
                else {
                    t.insert(at, s);
                    at += s.length;
                }
            }
        });
    } finally {
        d.off('update', capture);
    }
    return update && bytes(update);
}

/** The whole document as one update, for a checkpoint. */
function state(handle) {
    return bytes(Y.encodeStateAsUpdate(doc(handle)));
}

globalThis.ydoc = { newDoc, freeDoc, apply, text, edit, state };
