# Storage

Everything lives in one SQLite file, `app_data/phpad.sqlite`, plus `uploads/` for images. With APCu, new edits wait in memory for a moment first (the write buffer).

## SQLite settings

`app/src/Db.php`:

- **WAL mode with `synchronous = NORMAL`**: crash-safe in WAL (no corruption), without an fsync per commit, which on a slow disk caps the server at ~20 writes per second. A power cut can lose the last commits, which then never reached the other clients either.
- **`busy_timeout` 5 s**, so parallel requests wait instead of failing. If the lock is still busy after that, the API answers 503 and the browser retries.
- **Persistent connections under PHP-FPM**, one per worker. SQLite checkpoints and deletes the WAL when the last connection closes; with a connection per request that would happen at the end of nearly every request, and WAL mode would batch nothing (on a Raspberry Pi, 5 people typing then cause 1.6 MB/s of SD card writes). Details:
    - The persistent key contains the database file's inode, so a file replaced on disk (a restored backup) gets new connections.
    - A shutdown function rolls back a transaction a request left open (a fatal error or the time limit inside `BEGIN`), so the worker's next request does not start inside it while holding the write lock.
    - CLI scripts and the tests use ordinary connections.
    - The connection settings (`PRAGMA`s) are set once per connection; a kept one only checks `foreign_keys`.
- **Checkpoints after the response:** SQLite's automatic WAL checkpoint runs inside the commit that crosses the limit, so one unlucky request would wait for copying the WAL into the database file. Under PHP-FPM it is only a backstop at 10000 pages; about every 200th POST sends its response first (`fastcgi_finish_request()`) and then runs `PRAGMA wal_checkpoint(PASSIVE)` (`Db::checkpointSometimes()`).
- **1 KB pages** for new databases: each commit appends every page it changed to the WAL, about five for a stored update row (table, index, `sqlite_sequence`), so with 4 KB pages a commit writes about 20 KB. An existing database keeps its page size; `VACUUM` outside WAL mode would change it.
- **Migrations** (`app/migrations/NNN_name.sql`) never lose data: a table that changes shape is rebuilt with its rows copied over (`003_update_batches.sql`). A schema change goes in a new numbered file. With APCu, the migration check (a `glob()` plus a SELECT) runs once per database file (inode) and migrations folder (mtime) instead of on every request. A deploy that adds a migration changes the folder's mtime; a folder changed within the last two seconds is not trusted yet, because mtime has whole seconds and another file may follow in the same second.
- `pads.updated_at` is written at most once a minute per pad.
- With APCu, `PadStore::exists()` (asked by every edit and cursor move) remembers an existing pad for 60 s; deleting a pad forgets it at once.
- Bind integers with `PDO::PARAM_INT` when comparing against an expression without column affinity (`COALESCE(...)`, `MAX(...)`): `execute([...])` binds strings, and SQLite then compares as text.

## Write buffer

APCu is shared by everything running under the same PHP-FPM master, other users' pools included; phPad's entries are not protected against them (see [Installation](installation.md#apcu-and-other-users)). That is fine for Docker and for servers where only the operator can run PHP code, which is what phPad assumes.

With APCu, `app/src/UpdateBuffer.php` keeps new updates in APCu instead of committing each POST: one commit per edit costs about a third of an edit's CPU and causes most of the SD card writes on a Raspberry Pi.

- **Append:** under a short APCu lock, the next numbers come from an APCu counter, each update is stored as its own entry, then the "committed" counter is raised. The POST publishes and answers without touching SQLite.
- **Numbers** stay global and are never reused: the buffer reserves them in blocks of 1,000,000 in `sqlite_sequence`, so after an APCu restart counting continues above every number given out before, including lost ones.
- **Reading** (`PadStore::load()`): first the committed counter, then the pad's buffered entries up to it, then SQLite, merged by seq. A flush commits to SQLite before it removes entries from APCu, so an entry is always in one of the two places a reader looks, and readers see a prefix of the numbers (a writer stores its entries before it raises the counter).
- **Flush:** after any response, if updates are waiting, the first request takes the job (an APCu flag), waits 2 s (`PHPAD_WRITE_BUFFER_SECONDS`), writes everything in one transaction, one row per pad (`INSERT OR IGNORE` with the explicit numbers; updates of pads deleted meanwhile are dropped) and repeats while more arrive, for at most 10 rounds. Because any request does this, a periodic request (Docker's health check every 30 s, a cron job with curl) writes back what a writer's job left. Checkpoints and pad deletes flush first.
- **Flush now:** a request with the header `X-Phpad-Flush` writes everything waiting before it answers (`PadStore::flushNow()`). The Docker entrypoint sends one before it stops PHP-FPM. Harmless from anywhere: with nothing buffered it costs two APCu reads.
- **APCu full:** the updates go straight to SQLite, under the lock and with their numbers.
- **Locks** are APCu entries that expire after 60 s, so a lock whose holder died is freed. That is longer than anything done while holding one (a flush, or an append that writes to SQLite, each of which can wait 5 s for the database): a lock expiring under a live holder would hand out the same numbers twice. A request that cannot get a lock within 10 s answers 503, and the browser retries.
- **Checkpoints** check `upto_seq` against stored and buffered updates (one may be appended between the checkpoint's flush and its transaction), and drop the buffered ones they cover.
- **Lost counter:** should APCu evict the counter but not the entries, all buffered entries count as committed, so none becomes invisible or stays unwritten.
- **Price:** if PHP-FPM restarts or crashes, the last seconds of edits are lost on the server. Open tabs send them back when they reconnect (see below); only edits no open tab has any more are gone. Without APCu, or with `PHPAD_WRITE_BUFFER_SECONDS=0`, each POST commits at once.

## What a crash loses

| What goes down                  | Lost                                                                                                                                |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| nginx or nchan                  | nothing: edits are stored before they are published, and browsers catch up when they reconnect                                      |
| PHP-FPM (restart, crash, OOM)   | up to about 2 s with the write buffer; nothing without it                                                                           |
| the machine (power cut, kernel) | up to about 30 s: with `synchronous=NORMAL`, commits are in the kernel's page cache until it writes them out, plus the buffer's 2 s |

These are the server's losses. After a reconnect, every tab that may edit waits a random 0–5 s (after a server restart all tabs reconnect at once), loads the server's full state into a scratch Yjs document and compares: if its own document has more (edits the server lost), it sends the difference as a normal update (`PadSync.restoreServerState()` in `frontend/src/sync.js`, the decision in `missingOnServer()` in `frontend/src/recovery.js`). "More" means the server copy's Yjs snapshot changes (which items exist and which are deleted), not only its text: an insertion and its deletion that the server both lost leave the text unchanged, but without the deletion a tab that missed it would bring the deleted text back for good. A tab whose difference changes nothing sends nothing. `tests/js/recovery.test.mjs` runs these cases with Yjs alone (`make test-js`). Several tabs sending the same is harmless, Yjs ignores duplicates. So edits are only gone for good if no open tab has them any more, for example when everyone closed the pad, or the same power cut took the browsers down too.

## Data model

```sql
pads          (id TEXT PRIMARY KEY, num INT UNIQUE, title TEXT, created_at INT, updated_at INT)
updates       (seq INTEGER PRIMARY KEY AUTOINCREMENT, pad INT, data BLOB, parts BLOB NULL, created_at INT)
              -- index (pad, seq)
checkpoints   (id INTEGER PRIMARY KEY, pad INT, upto_seq INT, state BLOB, text TEXT,
               kind TEXT,            -- 'auto' | 'restore'
               created_at INT)
uploads       (id TEXT PRIMARY KEY, pad_id TEXT, mime TEXT, bytes INT, created_at INT, expires_at INT NULL)
presentations (id TEXT PRIMARY KEY, pad_id TEXT, control_hash TEXT, slide INT,
               heartbeat_at INT, created_at INT, ended_at INT NULL)
counters      (rate limits without APCu)
styles        (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT, hash TEXT, title TEXT, created_at INT)
              -- the site style, one row per publish, the newest in use; the newest 128 are kept
pad_tags      (pad INT, tag TEXT, PRIMARY KEY (pad, tag)) WITHOUT ROWID
              -- index (tag, pad); tags normalized (Tags::normalize())
schema_version(version INT)
```

- `updates` and `checkpoints` refer to the pad by `pads.num`, a small integer (a trigger numbers new pads), instead of repeating the 22-character id in every row and index entry. `uploads` and `presentations` keep `pad_id`: they have few rows. `pad_tags` uses `pads.num` too.
- An `updates` row is a batch: all updates of one pad from one write-buffer flush, or from one POST without the buffer. `seq` is the number of its last update; `data` holds the updates one after the other, and `parts` per update its distance below `seq` and its length (two 32-bit big-endian numbers), or is NULL for a single update. `PadStore::load()` unpacks them, so the API returns each update with its own number. A row per update would cost most of the SD card writes: on a Raspberry Pi with 60 people typing, about 680 bytes written per edit of perhaps 50 bytes, against about 200 with batches.
- A pad's current document is its newest checkpoint `state` plus every update with a number above `upto_seq` (plus what is still in the write buffer). A batch that reaches beyond a checkpoint stays until the next one; `load()` skips the updates in it the checkpoint covers.
- Deleting a pad removes the rows in all tables and the image files.
- `AUTOINCREMENT` matters: sequence numbers must never be reused after checkpoints delete updates.
