# Live sync

The server never interprets the document. Merging happens in the browser with a CRDT: Yjs, plus CodeMirror 6 and `y-codemirror.next`, which also gives named, colored remote cursors. PHP stores the Yjs update bytes and relays them through nchan on a per-pad channel.

## Sending

- The browser (`frontend/src/sync.js`, `PadSync`) batches edits for `send_delay_ms` (from `/api/me`, default 250 ms) and sends them as one POST. The POST carries the burst as separate keystroke updates with their timing (`{steps: [{t, u}]}`, `t` in ms from the first keystroke). The server stores the steps as updates (each with its own sequence number) and publishes them; other tabs replay them with the original rhythm, so remote text appears as typed instead of in jumps (cosmetic only: no later than the batch would arrive anyway).
    - Bursts with more than 100 keystrokes or spanning more than 3 s (big edits, everything typed while offline, retries piled up) are sent merged as a single step and appear at once.
    - If replays fall more than 0.5 s behind, the receiver applies at once instead of letting the delay grow.
- Unsent edits stay in the browser: a failed POST is retried (soon on 503, with backoff otherwise). On 401/403 the edits cannot be saved, so they do not hold back a reload.
- Cursor and presence data (the Yjs awareness protocol) is publish-only, over the same channel, and never stored. A browser sends it at most every 250 ms (always the latest position), and only when the cursor's relative position changes, which typing does not do. It carries a timestamp, so stale data replayed after a reconnect is ignored.

## Receiving

- Loading a pad: open the `EventSource` first, then load in `onopen` the latest checkpoint plus all newer updates. Live messages that arrive meanwhile are queued and applied after the load.
- Every reconnect calls `catchUp()` with `?after=<seq>`, and open tabs also catch up every 60 s, so a live message that got lost arrives within a minute.
- After a reconnect, a tab that may edit also gives the server back what it lost (a crash before the write buffer or the page cache reached the disk): it loads the full state into a scratch document and sends the difference if that changes the server's Yjs state. See [Storage](storage.md#what-a-crash-loses).
- Sequence numbers are global across pads, not contiguous per pad. `syncedSeq` therefore only advances from load responses, never from live messages.
- Loading reads checkpoint and updates in one read transaction (plus the write buffer, see [Storage](storage.md#write-buffer)), so a checkpoint stored in between cannot hide updates.

## nchan

`app/src/Nchan.php`:

- `subscribe($channel)` answers with an `X-Accel-Redirect` to the internal `/_nchan_sub/` location and exits. Nothing may be output before it, and the auth check must come first.
- `publish($channel, $data)` POSTs JSON to `http://127.0.0.1:8090/pub` (or over the Unix socket in `NCHAN_PUB_SOCKET`, which the Docker image uses) with the `NCHAN_KEY` env var as `X-Pub-Key`. It speaks HTTP/1.1 itself over a connection each PHP-FPM worker keeps open (`STREAM_CLIENT_PERSISTENT`): a new connection per publish (with curl) costs about 1.6 ms CPU on a Raspberry Pi. If nginx closed the kept connection meanwhile (it only does so between requests), the publish is sent again on a new one. `lastStatus()`: 201 delivered, 202 stored but nobody listening, 403 wrong key, 400 bad channel name, 0 no connection.
- **Malformed Yjs data is refused.** The server stores updates as they are and every browser applies them, so one broken update would break the pad for everyone who opens it later: a cut-off update makes loading fail ("Offline, retrying" for good), and a huge count hangs the tab, because Yjs's decoder reads zeros past the end instead of failing and then loops billions of times. `app/src/YjsUpdate.php` walks the binary format (Yjs 13, update v1: structs per client, item contents, lib0's `any` values, the delete set; awareness updates too) and answers 400 unless every length and count fits into the bytes left, every number is within JavaScript's safe integer range (2^53 - 1) and written in its shortest form, as lib0 writes it, and nothing follows the end. lib0's reader checks the range only before reading another byte, so a larger number in a last byte would silently lose precision, and a client id or clock would point at the wrong item. It does not apply anything, so a well-formed update can still be one Yjs rejects (it may refer to an item of the wrong kind): the browser applies every update on its own and skips one that throws (`applySafely()` in `sync.js`), which also covers data stored without the check. A fuzz run with about 7300 cut, flipped and padded variants of real updates found nothing the check accepts that hangs Yjs. Cost: about 14 ms for the saved version of a 38,000-character pad (on a Raspberry Pi roughly ten times that), a few microseconds for a keystroke.
- A failed publish is retried once on transient errors (0, 5xx); the data is stored either way, and open tabs catch up.
- Channel names are `[A-Za-z0-9_-]{1,200}`, derived on the server, never taken from the client: `pad_<id>_<generation>` and `pres_<id>_<generation>`. The generation is a hash of the server secret, the access level and all password hashes (`Config::accessGeneration()`). When a password is removed (or access tightened), messages go to a new channel: a live connection opened with the old access stays open in nginx but receives nothing more, and legitimate tabs reload because the config version changed. (nchan's `nchan_subscriber_timeout` cannot do this: it only ends idle connections.)
- nchan prefixes channels with the domain, keeps the last 20 messages per channel for 5 minutes and loses them on restart, so it only delivers; the database is the source of truth (store first, then publish).
- **Message size:** a large paste can produce an update too big for an nchan message. Above 60 KB the server publishes only `{type:"update-ref", seq}`, and clients fetch it with `GET /api/pads/{id}?after=…`.

The nchan configs (`dev/nginx/nchan.conf`, `dev/nginx/nchan-sub.conf`) are verbatim copies of the production configs:

- `nchan.conf` (http level): the publish server on `127.0.0.1:8090`. It maps the `X-Pub-Key` header through `/etc/nginx/nchan-keys.conf` to a domain, and the channel id becomes `<domain>_<chan>`.
- `nchan-sub.conf` (vhost level): the internal `/_nchan_sub/<chan>` location, with channel id `<server_name>_<chan>` and an EventSource ping every 30 s.
- Consequence: the domain in the key file must equal the vhost's first `server_name`.

## Checkpoints

Checkpoints (full Yjs state plus plain text) are created by a browser after idle time (see [Features](features.md#history)). Storing one deletes the updates it covers and thins old checkpoints (`Thinning`). That is why `?after=` also returns the checkpoint when it covers updates the client has not seen. Checkpoint bounds are checked per pad, and an identical retry returns the stored checkpoint.

## Load test

`dev/loadtest.mjs` simulates people the way the browser behaves: each keeps a real Yjs document and an SSE connection, puts the cursor somewhere and types a burst there. It measures POST latency, the time until a keystroke reaches the others (from sending, and from the batch's first keystroke), errors, and whether all documents end equal: live, after a catch-up, and for a fresh client that loads each pad from the server alone.

```bash
PHPAD_URL=https://pad.example.com PHPAD_PASSWORD=… [PHPAD_ADMIN_PASSWORD=…] node dev/loadtest.mjs 5,20x4,60x6
```

Stages are "people" or "people x pads". With the admin password, the test pads are deleted afterwards. Results on a Raspberry Pi: [Benchmark](benchmark.md).

- `BATCH_MS`: how long a person collects keystrokes before sending (the browser's `send_delay_ms`; default 100).
- `CHECKPOINT_MS`: the first person of each pad saves a version this often, the way the browser does (send own edits, load everything after `syncedSeq`, save state and text covering it), while the others keep typing. That exercises the write-buffer flush, deleting covered updates and catch-up across a version under load. Default 0 (off), so benchmarks without it stay comparable.
- `RESTART_AT=40 RESTART_CMD='…'`: runs the command (a server restart) that many seconds into each stage while everyone keeps typing. People then behave like the browser: the live connection reconnects, they catch up, and after 0–5 s send what the server lacks (`missingOnServer()` from `frontend/src/recovery.js`, the browser's own code); unsent edits are kept and sent again. Errors until everyone is back are counted apart; afterwards there must be none, and a fresh load must match. On a Raspberry Pi 3 with 60 people on 6 pads, a `docker compose restart` and a `docker compose kill` plus `up` both ended with everyone back after 11–12 s and every pad equal for all and for a fresh load; without the recovery step the fresh loads differed on every pad after a hard stop.
- `RESULT_JSON=1`: one machine-readable line per stage.
