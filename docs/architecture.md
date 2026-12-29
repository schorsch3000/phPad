# Architecture

phPad is a self-hosted, HedgeDoc-like collaborative Markdown editor: plain PHP + SQLite on the server, nginx + nchan for live push, Yjs + CodeMirror 6 in the browser. These pages record how it works and why; update them when a decision changes.

- [Features](features.md): pads, history, images, views, presentations
- [Live sync](sync.md): Yjs, nchan, catch-up, checkpoints
- [Auth and rate limits](auth.md)
- [Storage](storage.md): SQLite, the write buffer, the data model
- [Development](development.md): commands, tests, conventions

## Folders

phPad uses three sibling folders, with the same names in the repo and on the server:

| Folder                                | Content                                                                         | Deployment                      |
| ------------------------------------- | ------------------------------------------------------------------------------- | ------------------------------- |
| **`htdocs/`** (the webroot)           | `index.php` (a few lines that load the app) and the built frontend in `assets/` | replaced on deploy              |
| **`app/`** (outside the webroot)      | PHP source, CLI scripts, SQL migrations                                         | replaced on deploy              |
| **`app_data/`** (outside the webroot) | `config.php`, `phpad.sqlite`, `uploads/`                                        | **never touched by deployment** |

- With this layout no configuration is needed: the defaults are `../app` and `../app_data` relative to the webroot. `PHPAD_APP_DIR` and `PHPAD_DATA_DIR` in the PHP-FPM pool override them. The CLI scripts default to `app_data/` next to `app/`.
- Everything that changes at runtime, or that is secret, lives in `app_data/`. The config is there too, so a deploy can never overwrite passwords.
- The database schema is migrated automatically: on the first request after a deploy (guarded by a lock), or with `app/bin/migrate`. Migrations never lose data; a table that changes shape is rebuilt with its rows copied over.
- The deploy script (`dev/deploy`, also `make deploy`) builds the frontend, then rsyncs `app/` and then `htdocs/` (with `--delete`) into `DEPLOY_DIR` from `dev/deploy.env` (not committed). It only ever writes to `DEPLOY_DIR/htdocs` and `DEPLOY_DIR/app`.

Repo layout:

```
htdocs/            webroot: index.php, assets/ (esbuild output, gitignored, built by make)
app/
  src/             PHP classes (App with the route table, Config, Auth, Db, PadStore, UpdateBuffer, ..., Nchan.php)
  bin/             CLI: init-config, hash-password, password-cycle, check-config, rewrite-config, migrate, cleanup
  migrations/      numbered .sql files
  templates/       the HTML shell
app_data/          local development data (gitignored)
frontend/          JS source (CodeMirror 6, Yjs, markdown-it, DOMPurify), bundled into htdocs/assets/
docker/            the Docker image's configs and entrypoint
docs/              this documentation
tests/php/         PHPUnit tests
tests/js/          Node tests of the browser's sync logic
tests/e2e/         Playwright tests
dev/               local nginx and php-fpm config templates, start/stop/deploy scripts, the load test
connector/         phpad-mcp, the MCP connector for AI agents (Go, with Yjs bundled for goja; see mcp.md)
```

## Request flow

nginx `try_files` sends everything that is not a file to `htdocs/index.php`. `App::run()`:

1. loads the config (`config.php` plus Docker's `overrides.json`; with APCu cached for 15 s, see [Configuration](configuration.md#how-the-config-is-read)),
2. opens SQLite (persistent under PHP-FPM; pending migrations from `app/migrations/` are applied, a check APCu remembers per folder mtime; see [Storage](storage.md)),
3. dispatches through the route table in `App::dispatch()`. Handlers throw `HttpError` for error responses; `Http::json()` sends and exits.

After the response, shutdown functions may flush the write buffer, checkpoint the WAL, or run housekeeping (on about 1 % of requests), each after `fastcgi_finish_request()`.

Every response carries `X-Phpad-Version`, a short hash of `htdocs/assets/manifest.json` (which gets a fresh build id on every build, so every deploy) and the config files. A page that sees a different version than it started with shows a notice and reloads, but only once its edits have reached the server. Open pads notice within seconds (they talk to the server at least every 15 s); other pages ask every minute. `frontend/src/version.js`.

## Endpoints

Yjs updates, saved versions and cursor data that are not well-formed Yjs data are refused with 400 (see [Live sync](sync.md#nchan)). All `POST`s and `DELETE`s from logged-in users need the `X-CSRF-Token` header, except login and the presentation control calls, where the control token in the body is the secret. Anonymous requests carry no token: there is no login to abuse. "write" means the request needs write access under the current access level.

Pages (they all serve the same app shell):

- `GET /` — start page with a "new pad" button and the recent list from `localStorage`.
- `GET /p/{id}[/{title}]` — a pad. The title part only makes links readable; it is ignored.
- `GET /p/{id}/present/{pid}[/{title}]` — following a presentation.
- `GET /help` — the Markdown guide.
- `GET /sites` — the user's list of other sites to switch to (only in the browser, see [Features](features.md#other-sites)).
- `GET /pads[?tag=…&tag=…]` — the list of all pads as a page, filtered by tags (`pad_list`).
- `GET /admin/style` — the site style editor (admins; the page renders without the custom style).
- `GET /custom/{hash}.css` — a published site style (`Styles`), `Cache-Control: immutable`. Public, like the built assets.

Auth:

- `POST /api/login {password}` — sets the cookie and returns the role.
- `POST /api/logout`
- `GET /api/me` — returns the role (`anon`, `user` or `admin`), the access level, `can_read`, `can_write`, `can_list` (the list of all pads, `pad_list`), `can_search` (searching it, `pad_search`), `can_see_tags` and `can_edit_tags` (`tags`), the CSRF token, the upload mode, the default code colors, `send_delay_ms` and the site style (`{hash, title}`). Also the health check.

Any request with the header `X-Phpad-Flush` first writes back the write buffer (see [Storage](storage.md#write-buffer)).

Pads:

- `POST /api/pads [{tags}]` (write) — creates a pad and returns its id. With `tags`, it starts with them (403 unless the caller may set tags).
- `GET /api/pads?ids={id},{id},…` (read) — which of these pads (at most 100) exist, for the start page's recent list. IDs cannot be guessed, so this reveals nothing a request per pad would not.
- `GET /api/pads/{id}[?after={seq}]` (read) — returns the title, the newest checkpoint state and the updates after it, base64-encoded.
- `POST /api/pads/{id}/updates` (write) — body: `{steps: [{t, u}]}`, 1–100 Yjs updates (base64) with ms offsets 0–5000. Gives each its own sequence number, stores them (in the write buffer, then as one row per pad and flush; see [Storage](storage.md)), and publishes `{type:"update", seq, steps, client}` (`seq` of the last step).
- `POST /api/pads/{id}/awareness` (read) — cursor and presence. Published only, never stored. Rate-limited.
- `POST /api/pads/{id}/checkpoints` (write) — body: state, text, `upto_seq`. Stores the checkpoint, deletes the updates it covers, thins old checkpoints, and updates the title from the first H1.
- `GET /api/pads/{id}/checkpoints` (read) — the history list.
- `GET /api/pads/{id}/checkpoints/{cid}` (read) — one old version as text, for preview and restore.

Live events (nchan subscribe, after the access check):

- `GET /events/pad/{id}` — channel `pad_{id}_{generation}`.
- `GET /events/presentation/{pid}` — channel `pres_{pid}_{generation}`.

Images:

- `POST /api/pads/{id}/uploads` (login required, `uploads` not `off`) — multipart. Re-encodes the image and returns its `/img/{uid}` URL.
- `GET /img/{uid}` (read) — streams the file with a long cache header.

Presentations:

- `POST /api/pads/{id}/presentations` (read) — returns `{pid, control_token}`.
- `POST /api/presentations/{pid}/slide {token, slide}` — the presenter changes slides. Stored and published, with the sending tab's client id (the presenter's speaker view follows).
- `POST /api/presentations/{pid}/heartbeat {token}` — every ~10 s, published as well.
- `POST /api/presentations/{pid}/end {token}` — the end button.
- `GET /api/presentations/{pid}` — the current slide and whether it has ended. Ending by timeout is lazy: there is no server process. A presentation whose `heartbeat_at` is older than 30 s counts as ended. Viewers that hear no heartbeat for 30 s ask this endpoint.

- `GET /api/pads/all[?q=text][&tag=…&tag=…]` (whom `pad_list` allows, with `q` whom `pad_search` allows: admins by default; 401/403 otherwise) — all pads with title and last change; with `q`, the first 100 whose title or newest saved version contains the text, each with a snippet around the first match. With `tag` (repeated), only pads that have all of them (403 for whoever may not see tags). For those who may see tags, each pad has its `tags`.

Tags (404 with `tags` off; 401/403 for whoever may not see them, see [Features](features.md#tags)):

- `GET /api/tags` — `[{tag, count}]`, every tag in use with its number of pads, by name.
- `GET /api/pads/{id}/tags` — `{tags}`.
- `PUT /api/pads/{id}/tags {tags}` (whoever may set tags) — replaces the pad's tags, returns them normalized and sorted (400 for one that cannot be a tag), and publishes `{type:"tags", client}` to the pad's channel. The message has no tags: readers of the pad receive it too.
- `POST /api/tags/rename {from, to}` (admin) — renames a tag on every pad, or merges it into `to` if that exists. Returns `{tag, pads}`.

Admin:

- `DELETE /api/pads/{id}` (admin) — deletes the pad and publishes `{type:"deleted"}`.
- `GET /api/style` (admin) — the style in use (`source` with front matter, `hash`), or the template before the first publish (`hash` empty).
- `POST /api/style {source, base, force?}` (admin) — publishes. `base` is the hash the editor started from: if another one was published meanwhile, 409 unless `force`. 400 with the reason for front matter it does not accept, over 64 KB or not UTF-8. Returns `{hash, title}`.
- `GET /api/style/versions` (admin) — the kept versions, newest first; `GET /api/style/versions/{id}` — one version's source.

Every response carries `X-Phpad-Style`: the hash of the style in use, empty without one. `GET /api/me` returns it with the title as `style: {hash, title}`.

Housekeeping: `app/bin/cleanup` (cron), plus a cleanup on about 1 % of requests: removes expired images, thins checkpoints, cleans up ended presentations and expired rate-limit counters.

## Open

- Syncing the pad list across devices. Browsers have no web storage that syncs across devices.
