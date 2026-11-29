-- Updates are stored as batches: one row per pad per write-buffer flush, instead of one per keystroke burst,
-- and updates and checkpoints refer to their pad by a small integer instead of the 22-character id.
-- Existing rows are moved over unchanged (each old update becomes a batch of one).

-- pads.num: the integer key. pads keeps its id (used in URLs, and by uploads and presentations).
ALTER TABLE pads ADD COLUMN num INTEGER;
UPDATE pads SET num = rowid;
CREATE UNIQUE INDEX pads_num ON pads (num);
CREATE TRIGGER pads_num_new AFTER INSERT ON pads WHEN NEW.num IS NULL
BEGIN
    UPDATE pads SET num = (SELECT COALESCE(MAX(num), 0) + 1 FROM pads) WHERE rowid = NEW.rowid;
END;

-- seq: the sequence number of the batch's last update. data: the updates, concatenated. parts: NULL for a
-- single update, otherwise per update its distance below seq and its length (see PadStore::unpackBatch()).
-- Sequence numbers stay global and are never reused (AUTOINCREMENT).
CREATE TABLE updates_new (
    seq        INTEGER PRIMARY KEY AUTOINCREMENT,
    pad        INTEGER NOT NULL REFERENCES pads (num) ON DELETE CASCADE,
    data       BLOB NOT NULL,
    parts      BLOB,
    created_at INTEGER NOT NULL
);
INSERT INTO updates_new (seq, pad, data, created_at)
    SELECT u.seq, p.num, u.data, u.created_at FROM updates u JOIN pads p ON p.id = u.pad_id;
-- the counter, including numbers the write buffer reserved beyond the stored rows
DELETE FROM sqlite_sequence WHERE name = 'updates_new';
INSERT INTO sqlite_sequence (name, seq) SELECT 'updates_new', seq FROM sqlite_sequence WHERE name = 'updates';
DROP TABLE updates;
ALTER TABLE updates_new RENAME TO updates;
CREATE INDEX updates_pad_seq ON updates (pad, seq);

CREATE TABLE checkpoints_new (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    pad        INTEGER NOT NULL REFERENCES pads (num) ON DELETE CASCADE,
    upto_seq   INTEGER NOT NULL,
    state      BLOB NOT NULL,
    text       TEXT NOT NULL,
    kind       TEXT NOT NULL CHECK (kind IN ('auto', 'restore')),
    created_at INTEGER NOT NULL
);
INSERT INTO checkpoints_new (id, pad, upto_seq, state, text, kind, created_at)
    SELECT c.id, p.num, c.upto_seq, c.state, c.text, c.kind, c.created_at FROM checkpoints c JOIN pads p ON p.id = c.pad_id;
DELETE FROM sqlite_sequence WHERE name = 'checkpoints_new';
INSERT INTO sqlite_sequence (name, seq) SELECT 'checkpoints_new', seq FROM sqlite_sequence WHERE name = 'checkpoints';
DROP TABLE checkpoints;
ALTER TABLE checkpoints_new RENAME TO checkpoints;
CREATE INDEX checkpoints_pad_created ON checkpoints (pad, created_at);
