CREATE TABLE pads (
    id         TEXT PRIMARY KEY,
    title      TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);

CREATE TABLE updates (
    seq        INTEGER PRIMARY KEY AUTOINCREMENT,
    pad_id     TEXT NOT NULL REFERENCES pads(id) ON DELETE CASCADE,
    data       BLOB NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX updates_pad_seq ON updates (pad_id, seq);

CREATE TABLE checkpoints (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    pad_id     TEXT NOT NULL REFERENCES pads(id) ON DELETE CASCADE,
    upto_seq   INTEGER NOT NULL,
    state      BLOB NOT NULL,
    text       TEXT NOT NULL,
    kind       TEXT NOT NULL CHECK (kind IN ('auto', 'restore')),
    created_at INTEGER NOT NULL
);
CREATE INDEX checkpoints_pad_created ON checkpoints (pad_id, created_at);

CREATE TABLE uploads (
    id         TEXT PRIMARY KEY,
    pad_id     TEXT NOT NULL REFERENCES pads(id) ON DELETE CASCADE,
    mime       TEXT NOT NULL,
    bytes      INTEGER NOT NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER
);
CREATE INDEX uploads_pad ON uploads (pad_id);

CREATE TABLE presentations (
    id           TEXT PRIMARY KEY,
    pad_id       TEXT NOT NULL REFERENCES pads(id) ON DELETE CASCADE,
    control_hash TEXT NOT NULL,
    slide        INTEGER NOT NULL DEFAULT 0,
    heartbeat_at INTEGER NOT NULL,
    created_at   INTEGER NOT NULL,
    ended_at     INTEGER
);
