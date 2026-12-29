# Changelog

## Unreleased

Empty pads can be deleted by themselves, and people can switch between their phPad sites.

### Before updating

- Nothing to do besides the update: the new setting is off.

### New

- **`delete_empty_pads_after_days`** in `config.php` (Docker: `PHPAD_DELETE_EMPTY_PADS_AFTER_DAYS`): pads with no text, or only whitespace, are deleted with their history after this many days without a change. 0 (the default) is off, otherwise at least 7. A pad counts as empty only when the server knows its text: nobody ever wrote in it, or its newest saved version is blank and nothing was typed after it. See [docs/configuration.md](docs/configuration.md#configphp).
- **Other sites:** everyone who can read pads can keep a list of other phPad sites (other installations or tenants) and switch to them from the start page; the globe button opens the list at `/sites`. The list stays in the browser and goes along to the other site in the link's fragment, which no server sees, so all of one's sites keep the same list. A list from a link someone else made is taken only when confirmed. See [docs/features.md](docs/features.md#other-sites).

### For developers

- `Housekeeping::run()` takes the `PadStore`; `PadStore::deleteEmpty()` and `PadStore::isBlank()` are new.
- New page `/sites` (`frontend/src/views/sites.js`, `frontend/src/sites.js`), new tests `tests/js/sites.test.mjs` and `tests/e2e/sites.spec.js`.

## v0.7.0 (2026-12-23)

AI agents as editors, and a setting of its own for searching all pads.

### Before updating

- **Searching all pads is now admins only by default**, also where `pad_list` opens the list to others. To keep the search for them, set `pad_search` to the same value as `pad_list` in `config.php` (Docker: `PHPAD_PAD_SEARCH`). Nothing else changes.

### New

- **`phpad-mcp`, the MCP connector:** AI agents (Claude Code, Claude Desktop, any MCP client) list, search, read and edit pads, live alongside the people in them: their edits appear in open editors and merge with what people type. A single program for Linux, macOS and Windows, attached to each release. Each edit saves a version, so the agent's changes are in the history one by one. See [docs/mcp.md](docs/mcp.md).
- **`pad_search`:** who may search the titles and text of all pads, `admins` (default), `logged-in` or `everyone`, never more people than `pad_list` allows. Without it, the list has no search field. See [docs/configuration.md](docs/configuration.md#configphp).

### For developers

- `connector/` is a Go module (Go 1.26). `make test-connector` runs its tests, also against a local stack on port 8182; `make test-e2e` builds it when Go is installed and runs `tests/e2e/connector.spec.js`; `make connector` cross-builds it. Its Yjs is the browser's, bundled into the committed `connector/internal/ydoc/yjs.js`: run `make connector-js` after updating `yjs`.
- `/api/me` has `can_search`.

## v0.6.1 (2026-12-11)

A fix for the list of pads by tag.

### Before updating

- Nothing to do besides the update.

### Fixed

- On `/pads` with two or more tags selected, admins saw the text "false" where the "Rename or merge tag…" button is left out.

## v0.6.0 (2026-12-11)

Tags on pads.

### Before updating

- **Back up `app_data/`** as before every update. The first request adds one small table (migration 005, for the tags).
- Nothing else changes: tags are off until you switch them on.

### New

- **Tags:** with `'tags' => 'editors'` (or `'admins'`) in `config.php` (Docker: `PHPAD_TAGS`), pads get tags. A bar under a pad's toolbar shows them and, for whoever may set them, adds them with suggestions from the tags in use, naming a tag that would be new. The start page lists the tags with their number of pads; a click opens the list of the pads with that tag (`/pads?tag=…`, more tags narrow it), with "New pad tagged …". Admins rename or merge tags. Only people who may both see the list of all pads (`pad_list`) and edit pads see tags. See [docs/features.md](docs/features.md#tags).
- "All pads" on the start page is now a page of its own, `/pads`, so a filtered list can be bookmarked.

### For developers

- `GET /api/me` has `can_see_tags` and `can_edit_tags`. New endpoints: `GET /api/tags`, `GET`/`PUT /api/pads/{id}/tags`, `POST /api/tags/rename`; `POST /api/pads` takes `{tags}`, `GET /api/pads/all` takes `tag` (repeated) and returns each pad's `tags`. The pad channel gets `{type:"tags"}`. See [docs/architecture.md](docs/architecture.md#endpoints).
- `padTable()` in `frontend/src/views/admin.js` renders a list of pads for both the dialog and the `/pads` page.

## v0.5.0 (2026-12-01)

A tool to change the user password regularly.

### Before updating

- Nothing to do besides the update.

### New

- **`app/bin/password-cycle [folder or host] <number>`** adds a user password and removes the oldest user passwords beyond `<number>`, so the previous password keeps working for a while. It asks for the password, or reads it from stdin (e.g. from cron), and rewrites `config.php` like `rewrite-config`. With several sites, give the tenant's host or folder. See [docs/operations.md](docs/operations.md#passwords).

## v0.4.2 (2026-11-30)

Fixes for several sites over HTTP/3 and for links in struck-through text, and a setting for who sees the list of all pads.

### Before updating

- **Without Docker, with several sites:** add `fastcgi_param HTTP_HOST $host;` to the `location = /index.php` block of your nginx config (see below). Single sites and the Docker image need nothing.

### New

- **Who sees the list of all pads** is now a setting: `pad_list` in `config.php` (Docker: `PHPAD_PAD_LIST`) is `admins` (the default, as before), `logged-in` (user or admin password) or `everyone` who may read. The others get an "All pads" button on the start page and in the pad, with the list and its search but without delete buttons; deleting stays with admins. See [docs/configuration.md](docs/configuration.md#configphp).

### Fixed

- With several sites, browsers that came over HTTP/3 (Chromium-based ones switch to it quickly) got "Unknown host": HTTP/3 has no `Host` header, only `:authority`, and nginx did not pass it to PHP. The Docker image and the nginx example in the installation guide now pass `fastcgi_param HTTP_HOST $host;`. **Without Docker, add that line** to the `location = /index.php` block of your nginx config.
- A bare URL right before `~~` or `_` took them into the link: `~~see https://example.com~~` linked `https://example.com~~` and left the strikethrough open, and `_see https://example.com_` lost its link. Like on GitHub, a trailing `~` or `_` now ends the link; inside a URL they stay.

### For developers

- The list moved from `GET /api/admin/pads` to `GET /api/pads/all`; `GET /api/me` has `can_list`.

## v0.4.1 (2026-11-30)

A security fix: update soon.

### Before updating

- Nothing to do besides the update. If phPad answers with "phPad is not configured correctly" afterwards, the log says why: `config.php` printed text, most likely because `<?php` is missing at its start. Until v0.4.1, such a config was shown to every visitor, so in that case also change `server_secret` and the passwords.

### Security

- A `config.php` without `<?php` at its start (or one that prints anything) was sent to the browser as it is, with the server secret and the password hashes, on every request. phPad now drops whatever the config prints and answers with its error page instead; the log names the problem but not the content. This applies to the config of a single site, of each tenant, and to the tenant list.

## v0.4.0 (2026-11-30)

Several sites on one installation, and a site's own look and name, edited like a pad.

### Before updating

- **Back up `app_data/`** as before every update. The first request adds one small table (migration 004, for the site style); nothing is copied.
- Nothing else changes for a single site: same config, same nginx setup, and nobody is logged out.

### New

- **Several sites on one installation:** with `'multitenant' => true` and a list of host names in `app_data/config.php`, each host gets its own folder `app_data/<host>/` with config, database and images. Another name for a site is a symlink to its folder. Unknown hosts get a 404. Logins, live updates and rate limits are separate per site, also when a tenant was made by copying another one's `config.php`. `check-config`, `migrate` and `cleanup` handle every tenant, and the Docker image writes back every tenant's pending edits when it stops. See [docs/configuration.md](docs/configuration.md#several-sites-on-one-installation).
- **Site style:** admins give the site its own colors, fonts and name under "Site style" (start page, or a pad's Admin menu). It looks like a pad with a CSS editor, starts with every variable explained, shows the result while typing, formats with Prettier and refuses CSS it cannot read, and "Publish" applies it to every open page without reloading it. The last 128 versions are in its history. `?nocustom` on any address shows the site without it. See [docs/features.md](docs/features.md#site-style).

### Fixed

- `init-config` ignored its options when they came after the data folder (`init-config app_data --access=private`). Options and folder may now come in any order, `--access private` works too, and an invalid value is reported before anything is created.

### For developers

- Every response carries `X-Phpad-Style` (the hash of the site style in use); `GET /api/me` returns it with the title as `style`. New endpoints: `/api/style`, `/api/style/versions[/{id}]`, `/custom/{hash}.css`, the page `/admin/style`. See [docs/architecture.md](docs/architecture.md#endpoints).
- The CSS variables in `app/templates/custom.css` are now a public interface for site styles: a test keeps them in `style.css`, and renaming one belongs in the changelog.
- `tests/php/ServesHttp.php` runs phPad in PHP's built-in server (with APCu) for HTTP-level PHPUnit tests with chosen `Host` headers: `MultitenantTest`, `StyleHttpTest`.
- The history drawer (`versionDrawer()`) and `createEditor()` (a `language` option) are no longer pad-only. `@codemirror/lang-css` is a direct dependency.

## v0.3.0 (2026-11-29)

### New

- **Release archive:** every release on GitHub comes with `phPad-<version>.tar.gz` (and a `.sha256`): the ready-built `app/` and `htdocs/`, exactly what a deploy copies, for installing and updating without Node.js. See [docs/installation.md](docs/installation.md#1-copy-the-files).

### Fixed

- The check of incoming Yjs data accepted numbers beyond JavaScript's safe integer range (up to 2^56), which Yjs reads with silently lost precision, so a client id or clock could point at the wrong item. Numbers are now limited to 2^53 - 1 and must be in their shortest form, as Yjs writes them.

### For developers

- `make release-archive` builds the archive for the tag on HEAD; `.github/workflows/release.yml` builds it on every `v*` tag and publishes the GitHub release with the tag's changelog section as notes. The archive is reproducible: the same commit gives the same bytes.

## v0.2.0 (2026-11-29)

Lighter and faster under load, safer against losing edits, and a lot more to write with: math, diagrams and charts, a format button, downloads, a speaker view and comparing versions.

On a Raspberry Pi 3 with 60 people typing, 99 % of edits reach the others within 43 ms of being sent, with no errors (v0.1.0: up to 2.2 s, and from about 20 people on, live messages got lost). The SD card sees about 45 KB/s of writes instead of over 1 MB/s, phPad needs about 40 MB of memory, and with the new default send delay one CPU core. Details: [docs/benchmark.md](docs/benchmark.md).

### Before updating

- **Back up `app_data/`.** The first request after the update rebuilds two tables (migration 003), copying every row; on a large database that request takes a moment.
- **Requirements:** the PHP `curl` extension is no longer needed. Building the frontend (`make deploy`) needs Node.js 22.
- **Without Docker, add a cron job** that makes a request once a minute (Docker's health check does this already):
    ```cron
    * * * * * curl -fsS -o /dev/null https://pad.example.com/api/me
    ```
    With APCu, new edits wait in PHP-FPM's memory for about 2 seconds and are written together; any request writes back what is waiting, and this one makes sure it happens when nobody else is around. Before restarting PHP-FPM yourself, write them back with `curl -H 'X-Phpad-Flush: 1' https://pad.example.com/api/me` (the Docker container does this when it stops). If PHP-FPM crashes, open tabs send the server what it lost when they reconnect. `PHPAD_WRITE_BUFFER_SECONDS=0` writes every edit at once.
- **Config changes take up to 15 seconds** to apply when APCu is installed, because phPad caches the config. This includes removing a password. `PHPAD_CONFIG_CACHE_SECONDS=0` in the PHP-FPM pool reads the file on every request.
- **Keystrokes reach others about 0.25 s after typing** instead of 0.1 s: browsers collect them for 250 ms before sending (`send_delay_ms`), which halves the CPU phPad needs under load. `send_delay_ms => 100` in `config.php` restores the old feel.
- **Links carry the title in the path** (`/p/<id>/Sprint-planning` instead of `#Sprint-planning`), so jumping to a section keeps it. Old links still work.
- **New databases use 1 KB pages**, which cuts database writes by about three quarters. An existing database keeps its 4 KB pages; to switch, rebuild it while phPad is stopped: `sqlite3 phpad.sqlite 'PRAGMA journal_mode=DELETE; PRAGMA page_size=1024; VACUUM; PRAGMA journal_mode=WAL;'`.
- **Docker:** update and cursor requests are no longer in the access log.

### New

- **Math:** `$…$`, `$$…$$` and ` ```math ` blocks, drawn with KaTeX.
- **Diagrams and charts:** ` ```mermaid ` (flowcharts, sequence diagrams, pie, bar and line charts, …) and ` ```graphviz ` / ` ```dot `, in phPad's colors, light and dark. Math and diagram libraries load only when a pad uses them.
- **Format button** (Shift+Alt+F): tidies the Markdown with Prettier, as a normal edit that everyone sees and Ctrl+Z undoes.
- **`:::spoiler Title`** blocks, collapsed until clicked.
- **Downloads:** a pad as Markdown, as a self-contained web page (images, diagrams and formulas included, so it works offline), or printed or saved as PDF without the editor around it.
- **History:** "Changes since" shows what changed between a saved version and now.
- **Presentations:** speaker notes (a line starting with `Note:`) and a speaker view in a second window with the notes, the next slide and a clock; `----` also starts a slide.
- **Theme:** light or dark can be chosen in the status bar; by default it follows the system.
- **Admins** can search all pads by title and text ("All pads").
- **Start page:** recently opened pads that no longer exist are marked, with a button that removes them from the list.
- A pad that does not exist (deleted, or a wrong link) says so, instead of "Offline, retrying" forever.
- People who may only read get a notice when they try to type, explaining why it does not work; the Markdown guide does the same.
- While someone else edits a pad, a spinner runs in front of the tab title.
- Ctrl+A in the editor selects its text, not the whole page.
- Open tabs give the server back edits it lost in a crash or power cut: after a reconnect, a tab sends what the server is missing.
- Settings: `send_delay_ms` (Docker: `PHPAD_SEND_DELAY_MS`); `PHPAD_WRITE_BUFFER_SECONDS` and `PHPAD_CONFIG_CACHE_SECONDS` also work in Docker; `NCHAN_PUB_SOCKET` publishes to nchan over a Unix socket (the Docker image does).
- The documentation is reorganised: a short README, everything else by topic in [docs/](docs/README.md).

### Performance

- Edits are written to the database in batches, one row per pad, and SQLite's log is copied into the database after a response instead of inside one.
- Persistent SQLite connections under PHP-FPM; a kept connection skips its setup.
- PHP keeps one connection to nchan per worker instead of a new one per edit, which also keeps small Docker hosts from running out of connection-tracking entries under load.
- The config, the version header, the migration check and "does this pad exist" are cached in APCu, and the Docker image preloads all PHP classes.
- Without APCu, rate limits for cursors and anonymous edits cost a tenth of the database writes.

### Fixed

- One malformed Yjs update, sent by anyone allowed to edit, could make a pad impossible to open (loading failed, or the browser tab hung). Such data is now refused, and browsers skip a stored update they cannot apply instead of failing to load the pad.
- After a reconnect, a tab could drop a deletion that the server had lost: a tab that had missed it then brought the deleted text back for good, and the tabs disagreed from then on.
- Photos from phones and cameras showed sideways after uploading; the EXIF orientation is now applied before the metadata is stripped.
- Saved versions were checked against all pads instead of the pad's own edits; an identical retry returns the stored version.
- A version saved at the same moment as a pad was loaded could hide edits from that load.
- A lost live message could stay missing until a reload: a failed publish is retried once, and open tabs catch up every 60 s.
- Removing a password now also stops live updates on connections opened with it.
- Animated GIFs are refused with a message instead of losing their animation; images too large for PHP's memory limit are refused with their size instead of a server error.
- A `# heading` inside a code block counted as the pad's title.

### For developers

- `make test-js`: Node tests of the browser's sync logic with Yjs alone (`tests/js/`), also in the git hook and CI.
- New end-to-end tests, among them a full server restart that checks pads, history and images survive.
- The load test (`dev/loadtest.mjs`) behaves like the editor (cursor updates, batching, retries) and can save versions (`CHECKPOINT_MS`), restart the server in the middle (`RESTART_AT`, `RESTART_CMD`), change the batch window (`BATCH_MS`) and print machine-readable results (`RESULT_JSON`).

## v0.1.0

First release.
