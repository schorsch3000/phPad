# phPad design

Status: implemented and in use. This file records how phPad works and why; update it when a decision changes. Items marked **Open** are not decided yet.

phPad is a self-hosted, HedgeDoc-like collaborative Markdown editor for small teams or personal use. It is built with plain PHP, SQLite, nginx + nchan (via `app/src/Nchan.php`) and a small web UI.

## Pads

- The pad ID is a long random string, and the URL is `/p/<id>`. Because IDs cannot be guessed, the link is the only way to find a pad.
- The first H1 in the pad is its title. It also travels in the URL path (`/p/<id>/Team-meeting`, presentations `/p/<id>/present/<id>/Team-meeting`), updated live with `replaceState`, so a copied link says what it points to; the start page's and the admin list's links carry it too. The server and the router ignore that part (the router compares paths without it, so a new title does not rebuild the view), and the hash stays free for jumps to a section (`#h-…`, footnotes). It was in the hash before, where a jump to a section replaced it; a non-section hash from such an old link is dropped. `frontend/src/titlehash.js`. The browser derives it live from the text; the server stores it from each checkpoint (for the admin list).
- There is no public list of pads. The browser keeps a "recently opened" list (id, title, last opened) in `localStorage`. This list is per browser and is not synced across devices.
- Admins can list all pads and delete them. Deleting a pad also deletes its history and its uploaded images, and it tells connected clients that the pad is gone.

## Access and auth

- There is one access level for the whole installation, set in the config:
    1. fully public
    2. anyone can read, writing needs a login
    3. fully private, reading also needs a login
- There are two roles, `user` and `admin`. Each role has its own list of valid passwords. Admins can do everything users can.
- Several passwords per role are valid at the same time, which allows rolling password changes.
- Uploading images always needs a login, whatever the access level.
- Each person enters a display name, which is stored in `localStorage`. Names are not verified.

### Login cookie

- Logins use a long-lived cookie (for example one year). The cookie is not a PHP session.
- Cookie payload: `role`, `key_id`, `issued_at`, `mac`.
    - `key_id` is a short fingerprint of the password hash that was used to log in.
    - `mac = HMAC-SHA256(server_secret, role | key_id | issued_at | password_hash)`
- On each request, look up the password hash by `key_id` in the current config and verify the MAC.
- Removing a password from the config invalidates every cookie created with it. Rotating `server_secret` logs out everyone.
- This needs no database lookup and no stored sessions.
- Cookie flags: `Secure`, `HttpOnly`, `SameSite=Lax`.
- CSRF token: derived from the cookie, `HMAC(server_secret, "csrf" | mac)`. It is sent in the `X-CSRF-Token` header and checked with `hash_equals`. No PHP session is needed for it either.

## Collaboration

- Merging happens in the browser with a CRDT: Yjs, plus CodeMirror 6 and `y-codemirror.next`, which also gives named, colored remote cursors.
- PHP never interprets the document. It stores the Yjs update bytes in SQLite and relays them through nchan on a per-pad channel.
- Edits are batched every ~100 ms and sent as one POST. The POST carries the burst as separate keystroke updates with their timing (`{steps: [{t, u}]}`, `t` in ms from the first keystroke). The server stores each step as its own update and publishes the steps; other tabs replay them with the original rhythm, so remote text appears as typed instead of in jumps (cosmetic only: up to ~0.1 s later than an instant apply).
    - Bursts with more than 100 keystrokes or spanning more than 3 s (big edits, everything typed while offline) are sent merged as a single step and appear at once.
    - If replays fall more than 0.5 s behind, the receiver applies at once instead of letting the delay grow.
- nchan channels are `pad_<id>_<generation>` and `pres_<id>_<generation>`. The generation is a hash of the server secret, the access level and all password hashes (`Config::accessGeneration()`). When a password is removed (or access tightened), messages go to a new channel: a live connection opened with the old access stays open in nginx but receives nothing more, and legitimate tabs reload because the config version changed. (nchan's `nchan_subscriber_timeout` cannot do this: it only ends idle connections.)
- A failed publish is retried once on transient errors; open tabs also catch up every 60 s, so a lost live message arrives within a minute. Loading reads checkpoint and updates in one read transaction; checkpoint bounds are checked per pad, and an identical retry returns the stored checkpoint.
- Cursor and presence data is publish-only. A browser sends it at most every 250 ms (throttled, always the latest position). It is never stored, and it carries a timestamp so stale data replayed after a reconnect is ignored.
- Loading a pad: open the `EventSource` first, then load the latest checkpoint plus all newer updates.

## History

- A browser creates a checkpoint (plain text plus Yjs state) after about 1–2 minutes without typing, or every N minutes while people keep typing.
- Raw updates older than the newest checkpoint are deleted (compaction).
- Thinning of old checkpoints:
    - keep all checkpoints from the last 7 days
    - keep one per day for the last month
    - keep one per week for the last year
    - keep one per month after that
- Restore: the browser applies "current text to old text" as a normal edit, so everyone connected sees it live. The restore also creates a new checkpoint, so it can be undone.

## Image uploads

- Config: `uploads: "off" | "on" | "expire"`, plus `upload_ttl` for `expire`.
- Allowed types are PNG, JPEG, GIF and WebP. SVG is not allowed. Animated GIFs are rejected with a clear message (re-encoding with GD would keep only the first frame).
- Every image is re-encoded with GD. This strips EXIF data (including location) and blocks polyglot files.
- There is a size limit (`uploads.max_bytes`), a 40-megapixel limit, and before decoding phPad checks that the image fits into PHP's `memory_limit` (about 5 bytes per pixel), answering 413 with the dimensions instead of running out of memory.
- Files are stored outside the webroot with random names. PHP serves them after the same access check as pads.
- Expired files are removed by a cron job or by occasional cleanup during normal requests.
- The preview shows a placeholder for missing images.
- Images from other `https:` sites are allowed in pads (as in HedgeDoc). The Content-Security-Policy otherwise allows only the app's own origin.

## Views and presentations

- Normal mode has three views: editor only, editor + preview, preview only.
- `/help` is a read-only Markdown guide: `frontend/src/help.md`, bundled with the frontend and shown like a pad in split view (source and result, coupled scrolling), without any server state. Linked from the start page and, in a new tab, from every pad's toolbar. Prettier skips `help.md` so its syntax examples stay as written; when a Markdown feature is added, add it there too.
- In split view, editor and preview scroll together (like HedgeDoc): rendered blocks carry `data-line` with their source line, and scrolling one side scrolls the other to the same source position, interpolated between the nearest blocks. The side the user works with (mouse over it, scrolling, typing) leads; the other only follows, so they never fight. `frontend/src/scrollsync.js`.
- UI style: modern but simple, not fancy. Clean typography, plenty of whitespace, few colors, no heavy animations or UI framework.
- Fonts: Fira Sans for the UI and rendered text, Fira Code (with its ligatures) for the editor and code. Both are self-hosted from the build (Fontsource packages), so no requests go to font services.
- Accent color from the PHP logo palette (`#474A8A`, `#787CB5`, `#B0B3D6`), used sparingly: primary buttons, links, focus ring, the active view button, text selection, info boxes, the "ph" in the logo, the favicon and a 3 px line at the top of the header. Light mode uses `#474A8A` (white text on buttons), dark mode `#B0B3D6` (dark text on buttons); `#787CB5` is the top line and selection. Neutral grays and status colors (green synced, red live) stay as they are.
- Dark mode follows the system setting (`prefers-color-scheme`). There is no manual toggle. All colors are CSS variables with a light and a dark set. The presentation stage is always dark; the slide itself follows the theme.
- The approved look is the mockup at https://claude.ai/artifact/FdMCEN7t1CLf8itxJbktxW (main screen, presentation viewer, join dialog).
- Admin functions (list all pads, delete) are extra controls in the normal UI, shown only to admins. There is no separate admin page. The "Admin" menu works with the keyboard (arrow keys, Home/End, Escape). The pad list has a refresh button.
- Your own avatar in the toolbar is a button for changing your display name.
- Closing a tab with edits that have not reached the server yet asks for confirmation (`beforeunload`).
- On `pagehide` a tab removes its cursor at once, with a `fetch(..., {keepalive: true})`, which unlike `sendBeacon` can carry the CSRF header. Otherwise other people would see it for up to 30 s. A reload is harmless here: the tab simply rejoins.
- Headings get anchors `id="h-<slug>"` (the prefix avoids clashes with page names); a paragraph that is only `[TOC]` (HedgeDoc syntax) becomes a nested, linked table of contents. `frontend/src/toc.js`.
- Markdown beyond CommonMark (markdown-it plugins; the editor highlights the GitHub flavour): tables, ~~strikethrough~~, checkboxes from `[ ]` / `[x]` anywhere (lists, table cells, mid-sentence; not in code or links), which people who may edit can click: `frontend/src/checkboxes.js` tags each box with its block's source lines and its position there, and a click flips exactly that character as a normal edit, footnotes, `==mark==`, `H~2~O`, `x^2^`, definition lists, abbreviations, `:emoji:`, and `:::info` / `:::success` / `:::warning` / `:::danger` boxes with an optional title. All output still goes through DOMPurify. Math (KaTeX) and diagrams (Mermaid) are not included: both are large and would be loaded only on demand.
- Every API response carries `X-Phpad-Version`, a short hash of `htdocs/assets/manifest.json` (which gets a fresh build id on every build, so every deploy) and the config files. A page that sees a different version than it started with shows a notice and reloads, but only once its edits have reached the server. Open pads notice within seconds (they talk to the server at least every 15 s); other pages ask every minute. `frontend/src/version.js`.
- Code blocks have line numbers (a separate column, so highlighting across lines stays intact) and, except in presentations, a copy button. ` ```lang=N ` starts the numbering at N (HedgeDoc syntax; ` ```lang= ` starts at 1), and ` ```lang=0 ` switches the numbers off.
- Code blocks are syntax highlighted: in the preview and slides with highlight.js (its ~35 common languages, ` ```lang ` selects one), in the editor with CodeMirror's language parsers, each loaded only when a code block uses that language. Both use the same token colors (7 CSS variables). There are 7 color schemes (Dracula, GitHub, One, Solarized, Nord, Monokai, Gruvbox), each with a light and a dark variant. `code_theme` in `config.json` sets the default (Dracula if unset); each person can choose their own under "Code colors" in the status bar, stored in `localStorage`. The names must match in `Config::CODE_THEMES`, `frontend/src/theme.js` and `style.css`.
- Slides are separated by `---`. A slide is the largest 16:9 area that fits the window (thin margin), and its text scales with it, so a slide looks the same on a laptop and a projector. The controls float over the slide and fade out after 2.5 s without mouse movement (they stay while hovered or focused); `F` or the button toggles fullscreen. Arrow keys, Page Up/Down, Space, Home and End navigate.
- Starting a presentation creates a presentation ID. The link contains the pad ID and the presentation ID. Everyone who opens that link follows the presenter's current slide.
- The presenter gets a control token, stored in their browser. Viewers only follow.
- Slide changes are published over nchan. The current slide is also stored in SQLite, so late joiners start on the right slide.
- Viewers have a "follow presenter" checkbox, checked by default. When a viewer changes slides on their own, it unchecks itself. Checking it again jumps back to the presenter's slide.
- A presentation ends when the presenter clicks "end", or when the presenter's browser is gone:
    - The presenter's page sends a heartbeat every ~10 s.
    - If there is no heartbeat for ~30 s, the presentation ends. This grace period means a quick reload by the presenter does not end it.
    - There is deliberately no `sendBeacon` on `pagehide`: that event also fires on a reload, which would end the presentation.
- When a presentation ends, viewers see an "ended" notice with a link to the pad.

## Folders and deployment

phPad uses three sibling folders, with the same names in the repo and on the server:

| Folder                                | Content                                                                         | Deployment                      |
| ------------------------------------- | ------------------------------------------------------------------------------- | ------------------------------- |
| **`htdocs/`** (the webroot)           | `index.php` (a few lines that load the app) and the built frontend in `assets/` | replaced on deploy              |
| **`app/`** (outside the webroot)      | PHP source, CLI scripts, SQL migrations                                         | replaced on deploy              |
| **`app_data/`** (outside the webroot) | `config.php`, `phpad.sqlite`, `uploads/`                                        | **never touched by deployment** |

- With this layout no configuration is needed: the defaults are `../app` and `../app_data` relative to the webroot. `PHPAD_APP_DIR` and `PHPAD_DATA_DIR` in the PHP-FPM pool override them. The CLI scripts default to `app_data/` next to `app/`.
- Everything that changes at runtime, or that is secret, lives in `app_data/`. The config is there too, so a deploy can never overwrite passwords.
- The database schema is migrated automatically: on the first request after a deploy (guarded by a lock), or with `app/bin/migrate`. Migrations only ever add; they never drop data.
- The deploy script (`dev/deploy`, also `make deploy`) builds the frontend, then rsyncs `app/` and then `htdocs/` (with `--delete`) into `DEPLOY_DIR` from `dev/deploy.env` (not committed). It only ever writes to `DEPLOY_DIR/htdocs` and `DEPLOY_DIR/app`.

Repo layout:

```
htdocs/            webroot: index.php, assets/ (esbuild output, gitignored, built by make)
app/
  src/             PHP classes (App with the route table, Config, Auth, Db, PadStore, ..., Nchan.php)
  bin/             CLI: init-config, hash-password, migrate, cleanup
  migrations/      numbered .sql files
  templates/       the HTML shell
app_data/          local development data (gitignored)
frontend/          JS source (CodeMirror 6, Yjs, markdown-it, DOMPurify), bundled into htdocs/assets/
tests/php/         PHPUnit tests
tests/e2e/         Playwright tests
dev/               local nginx and php-fpm config templates, start/stop scripts
```

## Docker

- `Dockerfile`: a Node stage builds the frontend; the runtime image is Debian trixie with nginx + libnginx-mod-nchan, PHP-FPM 8.4 and tini, with `htdocs/` and `app/` under `/srv/phpad` and the data folder at `/data` (`PHPAD_DATA_DIR`, a volume; `docker-compose.yml` bind-mounts `./data`).
- `docker/entrypoint.sh`: creates the commented `config.php` on the first start, writes `overrides.json` from `PHPAD_*` environment variables on every start (`docker/apply-env.php`; the hash of an unchanged password is kept so logins stay valid), runs migrations, generates a fresh `NCHAN_KEY` per start (nginx and PHP only talk inside the container), runs housekeeping every 15 minutes, then php-fpm and nginx. If either exits, the container exits.
- nginx uses the production nchan configs from `dev/nginx/` unchanged plus `docker/site.conf` (real client IP from private-network proxies, `X-Accel-Buffering: no` on the SSE responses only, no access log lines for update and cursor POSTs and live connections) and `docker/nchan-pub-socket.conf`.
- PHP publishes over a Unix socket (`NCHAN_PUB_SOCKET=/run/nchan/pub.sock`; `docker/nchan-pub-socket.conf` serves the publish location there once more). Over TCP, every publish was a new connection, and on a Raspberry Pi with Docker the kernel's connection-tracking table (7680 entries, 120 s each after close) ran full at about 20 people typing: publishes were dropped, edits arrived only with the next catch-up. The socket also saves the connection setup (about 1.8 ms CPU and 4 ms wall time per publish on the Pi went into curl). The entrypoint removes a socket file left over from a hard stop, otherwise nginx cannot bind.
- The login cookie is `Secure` only when the request came over HTTPS (directly or `X-Forwarded-Proto: https`), so the container also works over plain HTTP on a LAN.
- `.github/workflows/docker.yml` builds the image, runs `docker/smoke-test.sh` against it (login, pad, edit stored and delivered live), and pushes `ghcr.io/<owner>/phpad` (amd64 + arm64) from main and version tags.

## Config

`config.php` in the data folder returns an array. `app/bin/init-config` writes it from `Config::template()`: every option with its default and a comment, so the file explains itself (`init-config --admin-password=… --user-password=… --access=… --uploads=…` fills values in).

- It is read by `Config::fromDataDir()`; `opcache_invalidate()` before the `require` makes edits apply, also with `opcache.validate_timestamps=0`. A syntax error becomes "config.php line N: …".
- With APCu, `App::configAndVersion()` keeps the loaded config and the version fingerprint for 15 s (`PHPAD_CONFIG_CACHE_SECONDS`; 0 in the dev stack, where the tests rewrite the config) without looking at the files. Compiling `config.php` again plus the fingerprint cost about a fifth of a keystroke's CPU time on a Raspberry Pi. Config edits, revoked passwords and deploys therefore take up to 15 s to apply.
- `overrides.json` next to it is machine-written (the Docker entrypoint, from `PHPAD_*` variables) and wins over `config.php`; password lists are combined. So no tool ever rewrites the commented file.
- `app/bin/rewrite-config` rewrites the file from its current values (template formatting, all comments, new options with their defaults), keeping `<file>.bak` and listing settings it could not carry over. It also converts the older `config.json`, which is still read, with a warning.
- Unknown keys produce warnings (`app/bin/check-config`, and the PHP log on page loads).
- `rate_limits` (default `true`) switches the per-IP limits off; only the end-to-end tests do that, because all their requests come from one IP.

## Write buffer (APCu)

With APCu, `UpdateBuffer` keeps new updates in APCu instead of committing each POST: one commit per edit cost about a third of an edit's CPU and most of the SD card writes on a Raspberry Pi.

- **Append:** under a short APCu lock, the next numbers come from an APCu counter, each update is stored as its own entry, then the "committed" counter is raised. The POST publishes and answers without touching SQLite.
- **Numbers** stay global and are never reused: the buffer reserves them in blocks of 1,000,000 in `sqlite_sequence`, so after an APCu restart counting continues above every number given out before, including lost ones.
- **Reading** (`PadStore::load()`): first the committed counter, then the pad's buffered entries up to it, then SQLite as before, merged by seq. A flush commits to SQLite before it removes entries from APCu, so an entry is always in one of the two places a reader looks, and readers see a prefix of the numbers (a writer stores its entries before it raises the counter).
- **Flush:** after any response, if updates are waiting, the first request takes the job (an APCu flag), waits 2 s (`PHPAD_WRITE_BUFFER_SECONDS`), writes everything in one transaction (`INSERT OR IGNORE` with the explicit numbers; updates of pads deleted meanwhile are dropped) and repeats while more arrive, for at most 10 rounds. Because any request does this, a periodic request (Docker's health check every 30 s, a cron job with curl) writes back what a writer's job left. Checkpoints and pad deletes flush first.
- **APCu full:** the updates go straight to SQLite, under the lock and with their numbers.
- **Price:** if PHP-FPM restarts or crashes, the last seconds of edits are lost; browsers do not send them again. Without APCu, or with `PHPAD_WRITE_BUFFER_SECONDS=0`, each POST commits as before.

## Data model (SQLite)

The database uses WAL mode with `synchronous = NORMAL` (crash-safe in WAL; no fsync per commit, which on a slow shared-hosting disk had capped the server at ~20 writes per second) and a 5 s `busy_timeout`, so parallel requests wait instead of failing. If the lock is still busy after that, the API answers 503 and the browser retries; `pads.updated_at` is written at most once a minute per pad. `dev/loadtest.mjs` is a load test against a running instance.

Under PHP-FPM the connections are persistent, one per worker (`Db::open()`). SQLite checkpoints and deletes the WAL when the last connection closes, and with a connection per request that happened at the end of nearly every request, so WAL mode never batched anything: on a Raspberry Pi, 5 people typing caused 1.6 MB/s of SD card writes. With persistent connections the WAL stays and SQLite checkpoints every 1000 pages. Two guards come with it:

- The persistent key contains the database file's inode, so a file replaced on disk (a restored backup) gets new connections.
- A shutdown function rolls back a transaction a request left open (a fatal error or the time limit inside `BEGIN`), so the worker's next request does not start inside it while holding the write lock.

CLI scripts and the tests use ordinary connections.

With persistent connections, SQLite's automatic checkpoint (copying the WAL into the database file) is only a backstop at 10000 pages: it runs inside the commit that crosses the limit, so one unlucky request waited for it, which was most of the p99 under load. Instead, about every 200th POST sends its response first (`fastcgi_finish_request()`) and then runs `PRAGMA wal_checkpoint(PASSIVE)` (`Db::checkpointSometimes()`). New databases use 1 KB pages: each commit appends every page it changed to the WAL, about five for a stored keystroke batch (table, index, `sqlite_sequence`), so 4 KB pages meant about 22 KB written per edit. An existing database keeps its page size; `VACUUM` outside WAL mode would change it.

With APCu, the migration check (a `glob()` over `app/migrations/` plus a SELECT) runs once per database file (inode) and migrations folder (mtime) instead of on every request. A deploy that adds a migration changes the folder's mtime; a folder changed within the last two seconds is not trusted yet, because mtime has whole seconds and another file may follow in the same second.

```sql
pads          (id TEXT PRIMARY KEY, title TEXT, created_at INT, updated_at INT)
updates       (seq INTEGER PRIMARY KEY AUTOINCREMENT, pad_id TEXT, data BLOB, created_at INT)
              -- index (pad_id, seq)
checkpoints   (id INTEGER PRIMARY KEY, pad_id TEXT, upto_seq INT, state BLOB, text TEXT,
               kind TEXT,            -- 'auto' | 'restore'
               created_at INT)
uploads       (id TEXT PRIMARY KEY, pad_id TEXT, mime TEXT, bytes INT, created_at INT, expires_at INT NULL)
presentations (id TEXT PRIMARY KEY, pad_id TEXT, control_hash TEXT, slide INT,
               heartbeat_at INT, created_at INT, ended_at INT NULL)
schema_version(version INT)
```

- A pad's current document is its newest checkpoint `state` plus every `updates` row with `seq > upto_seq`.
- Deleting a pad removes the rows in all tables and the image files.

## Rate limits and APCu

APCu is optional but recommended for more than a handful of users. When the extension is installed and enabled for PHP-FPM, rate-limit counters live in APCu. Without it they live in the SQLite table `counters`, so the limits work either way. All limits are per client IP, with fixed time windows: The high limits (cursor updates, anonymous edits) are counted by sampling there: only every 10th request writes, adding 10, so they cost a tenth of the SQLite writes; logins and the other small limits are counted exactly.

| What                                                              | Limit                                                  |
| ----------------------------------------------------------------- | ------------------------------------------------------ |
| login attempts                                                    | 10 per 15 min                                          |
| new pads                                                          | 60 per hour                                            |
| updates from anonymous users (only possible with access `public`) | 600 per minute                                         |
| cursor/presence messages                                          | 3000 per minute (a browser sends at most 4 per second) |
| image uploads                                                     | 60 per hour                                            |

Too many requests are answered with `429`. Housekeeping deletes expired counters.

## Endpoints

All `POST`s and `DELETE`s from logged-in users need the `X-CSRF-Token` header, except login and the presentation control calls, where the control token in the body is the secret. Anonymous requests carry no token: there is no login to abuse. "write" means the request needs write access under the current access level.

Pages (they all serve the same app shell):

- `GET /` — start page with a "new pad" button and the recent list from `localStorage`.
- `GET /p/{id}` — a pad.
- `GET /p/{id}/present/{pid}` — following a presentation.

Auth:

- `POST /api/login {password}` — sets the cookie and returns the role.
- `POST /api/logout`
- `GET /api/me` — returns the role (`anon`, `user` or `admin`), the access level, the CSRF token and the upload mode.

Pads:

- `POST /api/pads` (write) — creates a pad and returns its id.
- `GET /api/pads/{id}` (read) — returns the title, the newest checkpoint state and the updates after it, base64-encoded.
- `POST /api/pads/{id}/updates` (write) — body: `{steps: [{t, u}]}`, 1–100 Yjs updates (base64) with ms offsets 0–5000. Stores each as its own update, then publishes `{type:"update", seq, steps, client}` (`seq` of the last step).
- `POST /api/pads/{id}/awareness` (read) — cursor and presence. Published only, never stored. Rate-limited.
- `POST /api/pads/{id}/checkpoints` (write) — body: state, text, `upto_seq`. Stores the checkpoint, deletes the updates it covers, thins old checkpoints, and updates the title from the first H1.
- `GET /api/pads/{id}/checkpoints` (read) — the history list.
- `GET /api/pads/{id}/checkpoints/{cid}` (read) — one old version as text, for preview and restore.

Live events (nchan subscribe, after the access check):

- `GET /events/pad/{id}` — channel `pad_{id}`.
- `GET /events/presentation/{pid}` — channel `pres_{pid}`.

Images:

- `POST /api/pads/{id}/uploads` (login required, `uploads` not `off`) — multipart. Re-encodes the image and returns its `/img/{uid}` URL.
- `GET /img/{uid}` (read) — streams the file with a long cache header.

Presentations:

- `POST /api/pads/{id}/presentations` (read) — returns `{pid, control_token}`.
- `POST /api/presentations/{pid}/slide {token, slide}` — the presenter changes slides. Stored and published.
- `POST /api/presentations/{pid}/heartbeat {token}` — every ~10 s, published as well.
- `POST /api/presentations/{pid}/end {token}` — the end button.
- `GET /api/presentations/{pid}` — the current slide and whether it has ended.
    - Ending by timeout is lazy: there is no server process. A presentation whose `heartbeat_at` is older than 30 s counts as ended. Viewers that hear no heartbeat for 30 s ask this endpoint.

Admin:

- `GET /api/admin/pads` — all pads with title, size and last change.
- `DELETE /api/pads/{id}` (admin) — deletes the pad and publishes `{type:"deleted"}`.

Housekeeping:

- `bin/cleanup` (cron), plus a cleanup on about 1 % of requests: removes expired images, thins checkpoints, and cleans up ended presentations.

**Message size:** a large paste can produce a Yjs update that is too big for an nchan message. Above a limit (for example 64 KB), the server publishes only `{type:"update-ref", seq}`, and clients fetch it from `GET /api/pads/{id}?after={seq}`.

## Development and testing

- **PHP:** PHPUnit and PHPStan as Composer _dev_ dependencies. There are still no runtime dependencies, and `vendor/` is never deployed.
- **Frontend:** npm + esbuild. `make build` writes to `htdocs/assets/`, which is not in git. `make up`, `make test-e2e` and `make deploy` build it first, so the server needs no Node; the deploying machine does.
    - Every built file name carries a content hash, so nginx serves `/assets/` with a one-year `immutable` cache. `assets/manifest.json` names the current entry script and stylesheet for the PHP page shell.
    - The start page loads about 10 KB of JavaScript. The editor and presentation views are separate chunks; the start page preloads the editor chunk when the browser is idle.
    - A tab still running an older build may request a chunk that a deploy removed. It then reloads once to get the current build.
- **Local end-to-end setup**, all as a normal user, with no root needed once the packages are installed:
    - `dev/up` writes nginx and php-fpm configs from templates into `dev/run/`. It starts nginx on `127.0.0.1:8080` plus the nchan publish server on `127.0.0.1:8090`, and php-fpm on a unix socket, and it creates `app_data/` with a test `config.php`. `dev/down` stops everything.
    - `dev/nginx/` holds verbatim copies of the production nchan configs, and the local setup includes them unchanged:
        - `nchan.conf` (http level): the publish server on `127.0.0.1:8090`. It maps the `X-Pub-Key` header through `/etc/nginx/nchan-keys.conf` to a domain, and the channel id becomes `<domain>_<chan>`. It keeps 20 messages per channel for 5 min.
        - `nchan-sub.conf` (vhost level): the internal `/_nchan_sub/<chan>` location, with channel id `<server_name>_<chan>` and an EventSource ping every 30 s.
        - Consequence: the domain in the key file must equal the vhost's first `server_name`. Locally that means `server_name localhost`, with a key file mapping the dev key to `localhost`. The `include` path of the key file is rewritten to `dev/run/` by `dev/up`; that is the only change.
- **Playwright e2e tests** (Chromium, several browser contexts in one test):
    - two people edit the same pad and see each other's text and named cursors
    - an edit survives a reload and an nchan restart (catch-up from SQLite)
    - login, logout, and a removed password invalidating the cookie
    - the three access levels
    - a presenter changes slides, a viewer follows, the checkbox unchecks on its own navigation, and the presentation ends when the presenter closes the tab
    - history restore
    - image upload in all three upload modes
    - admin list and delete
- **CI (GitHub Actions)** on `schorsch3000/phpad` (the repo does not exist yet; the current remote is `ssh://soft/phPad`), one workflow:
    - `php`: `php -l`, PHPStan, PHPUnit (PHP 8.4)
    - `frontend`: ESLint, Prettier check, and a build
    - `e2e`: `apt install nginx libnginx-mod-nchan php8.4-fpm`, `dev/up`, `npx playwright install --with-deps chromium`, run the tests, and upload traces when they fail
- Routing: the production vhost sends unknown paths to `/index.php` via `try_files`, so clean URLs like `/p/{id}` work. The local vhost does the same.

## Open

- Syncing the pad list across devices. Browsers have no web storage that syncs across devices.
