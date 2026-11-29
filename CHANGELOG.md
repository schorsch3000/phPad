# Changelog

## Unreleased

Much faster and lighter under load. On a Raspberry Pi 3 with 60 people typing, 99 % of keystrokes now reach the others within 43 ms of being sent, with no errors; v0.1.0 took up to 2.2 s there (under a somewhat heavier load model) and lost live messages from about 20 people on. Writes to the SD card dropped from over 1 MB/s to 44 KB/s. See [docs/benchmark.md](docs/benchmark.md).

### Changed behaviour: please read before updating

- **Config changes take up to 15 seconds to apply** when APCu is installed, because phPad caches the config. This includes removing a password: logins made with it stop working within 15 s. `PHPAD_CONFIG_CACHE_SECONDS=0` in the PHP-FPM pool reads the file on every request as before.
- **Edits are written to the database in batches** when APCu is installed: new edits wait in PHP-FPM's memory for about 2 seconds. If PHP-FPM crashes or restarts, those seconds are lost on the server; open tabs send them back when they reconnect. `PHPAD_WRITE_BUFFER_SECONDS=0` writes every edit at once. The Docker container writes them back before it stops; before restarting PHP-FPM yourself, `curl -H 'X-Phpad-Flush: 1' https://pad.example.com/api/me` does the same.
- **Add a cron job** that makes a request once a minute, so edits never wait longer than that when nobody else is active (not needed in Docker, its health check does it):
    ```cron
    * * * * * curl -fsS -o /dev/null https://pad.example.com/api/me
    ```
- **Links carry the title in the path:** `/p/<id>/Sprint-planning` instead of `/p/<id>#Sprint-planning`, so jumping to a section (`[TOC]`, footnotes) no longer replaces it. Old links still work and are corrected.
- **New databases use 1 KB pages**, which cuts database writes by about three quarters. An existing database keeps its 4 KB pages; to switch, rebuild it while phPad is stopped (`sqlite3 phpad.sqlite 'PRAGMA journal_mode=DELETE; PRAGMA page_size=1024; VACUUM; PRAGMA journal_mode=WAL;'`), or start with a fresh one.
- **Keystrokes reach others about 0.25 s after typing** instead of 0.1 s: browsers now collect them for 250 ms before sending (`send_delay_ms`), which halves phPad's CPU under load. Set `send_delay_ms => 100` for the old behaviour. See [docs/benchmark.md](docs/benchmark.md#batch-window).
- **The database is rebuilt once** on the first request after the update (migration 003): updates and checkpoints get new tables, with every row copied over. On a large database that request takes a moment; a backup before updating is a good idea as always.
- **Docker:** PHP publishes to nchan over a Unix socket, and update and cursor requests are no longer in the access log.

### New

- Open tabs give the server back edits it lost (after a crash or power cut): after a reconnect, a tab compares its document with the server's and sends what is missing.
- A pad that does not exist (deleted, or a wrong link) says so, instead of showing "Offline, retrying" forever.
- The start page marks recently opened pads that no longer exist on the server, with a button that removes them from the list.
- `NCHAN_PUB_SOCKET`: publish to nchan over a Unix socket instead of TCP. Without it, a small Docker host's connection-tracking table could fill up under load and drop live updates. See [docs/installation.md](docs/installation.md).
- Admins can search all pads by title and text ("All pads").
- Theme: light or dark can be chosen in the status bar; by default it still follows the system.
- History: "Changes since" shows what changed between a saved version and now.
- Presentations: speaker notes (`Note:` in a slide) and a speaker view in a second window with the notes, the next slide and a clock; `----` also starts a slide.
- Download a pad as Markdown or as a standalone web page (images, diagrams and formulas included, so it works offline), or print it (or save it as PDF) without the editor around it.
- Math: `$…$`, `$$…$$` and ` ```math ` blocks, drawn with KaTeX (loaded only when a pad has math).
- `:::spoiler Title` blocks, collapsed until clicked.
- Diagrams: ` ```mermaid ` and ` ```graphviz ` / ` ```dot ` code blocks are drawn (in the preview, presentations and history). Both libraries load only when a pad uses them.
- A "Format" button (Shift+Alt+F) tidies a pad's Markdown with Prettier, as a normal edit that everyone sees and Ctrl+Z undoes.
- Ctrl+A in the editor selects its text, not the whole page; a spinner in the tab title shows while someone else edits the pad.
- `send_delay_ms` in the config (Docker: `PHPAD_SEND_DELAY_MS`): how long browsers collect keystrokes before sending (see above).
- Docker: `PHPAD_WRITE_BUFFER_SECONDS` and `PHPAD_CONFIG_CACHE_SECONDS` can be set in the environment.
- Documentation restructured: a short README, everything else by topic in [docs/](docs/README.md).

### Performance

- Persistent SQLite connections under PHP-FPM: before, the database log was rewritten and deleted after nearly every request.
- The config, the version header and the database migration check are cached in APCu.
- SQLite's log is copied into the database after a response instead of inside one.
- PHP keeps its connection to nchan open across requests instead of a new one per publish, a kept database connection skips its setup, existing pads are remembered in APCu, and the Docker image preloads all classes: about 30 % less CPU under load.
- Edits are written in batches (see above), and each pad's edits of a batch are stored as one row, with the pad referred to by an integer: about 70 % fewer database writes.

### Fixed

- Recovery after a reconnect no longer drops deletions that leave the text unchanged: if the server lost both an insertion and its deletion, a tab that had missed the deletion could bring the deleted text back for good, and the tabs disagreed from then on.
- Photos from phones and cameras no longer show sideways after uploading: the EXIF orientation is applied before the metadata is stripped.
- Malformed Yjs updates are refused (400). Before, one request from anyone allowed to edit could make a pad impossible to open (it failed to load, or hung the browser tab). Browsers also skip a stored update that Yjs cannot apply, instead of failing to load the pad.

- Checkpoint bounds were checked against all pads instead of the pad's own updates; an identical retry now returns the stored checkpoint.
- Loading a pad reads checkpoint and updates consistently, so a checkpoint stored at the same moment cannot hide edits.
- A failed publish to nchan is retried once, and open tabs catch up every 60 s, so a lost live message arrives within a minute.
- Removing a password also stops live updates on connections opened with it.
- Animated GIFs are refused with a message (only the first frame would be kept); images too large for PHP's memory limit are refused with their size instead of a server error.
- Without APCu, rate limits for cursors and anonymous edits cost a tenth of the database writes.
- A `# heading` inside a code block no longer counts as the pad's title.
- The load test (`dev/loadtest.mjs`) sends cursor updates like the editor and merges retried batches like the browser.

## v0.1.0

First release.
