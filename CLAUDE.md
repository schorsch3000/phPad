# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

phPad is a self-hosted, HedgeDoc-like collaborative Markdown editor: plain PHP + SQLite on the server, nginx + nchan for live push, Yjs + CodeMirror 6 in the browser. `DESIGN.md` holds the design decisions (sync model, auth, history, uploads, presentations, endpoints, data model). Read it before changing behaviour and update it when a decision changes.

## Commands

Everything goes through the Makefile (`make` lists the targets):

```bash
make install        # Composer + npm dev tools, pretty-php PHAR, enables the pre-commit hook
make build          # bundle frontend/src -> htdocs/assets (not in git; up, test-e2e and deploy run it)
make up / make down # local stack on http://localhost:8080 (passwords: user / admin)
make check          # everything: analyse + format-check + test (PHPUnit and e2e)
make pre-commit     # what the git hook runs: like check, without the e2e tests (CI runs them)
make analyse        # lint-php, stan (PHPStan level 8), rector-check, eslint
make test-php       # PHPUnit;  vendor/bin/phpunit --filter 'AuthTest::testAccessLevels' for one test
make test-e2e       # Playwright, starts its own stack on :8181;  npx playwright test -g "presenter" for one
make fix            # applies Rector, then formats (pretty-php for PHP, Prettier for the rest)
```

- `make check` never changes source files (`test-e2e` rebuilds `htdocs/assets`, which is not in git). After editing code, run `make fix` before committing, or the pre-commit hook fails on `rector-check` / `format-check`.
- pretty-php is a downloaded PHAR in `tools/` (pinned version and SHA-256 in the Makefile), because its Composer package conflicts with PHPUnit 12. Prettier only sees files git knows (committed or staged), so untracked notes are left alone; `git add` a new file before `make fix`, or it stays unformatted until the hook complains, and it skips `composer.json` and `package.json`, because Composer and npm write them.

- `dev/up` runs nginx (with nchan) and php-fpm as the current user, with configs rendered into `dev/run/`. It stops any running dev stack first, so the e2e run and a manual `dev/up` cannot run at the same time (both need the nchan publish port 8090).
- The nchan module creates `/var/lib/nginx/body` at startup regardless of config; that folder must exist and be writable (the container image does this).
- `dev/nginx/nchan.conf` and `dev/nginx/nchan-sub.conf` are verbatim copies of the production configs. Keep them unchanged; local differences belong in the `*.template` files.
- Frontend changes are not visible until `make build`. `htdocs/assets/` is build output and gitignored; `make deploy` builds it before uploading, and without it the PHP shell answers 503 with a hint. Built files carry content hashes; `htdocs/assets/manifest.json` tells `App::shell()` the current entry script and stylesheet. The editor views are lazy-loaded chunks (the start page preloads them). Views import `navigate` from `router.js`, never from `main.js`, because importing `main.js` would copy the stylesheet into every chunk.
- The dev container allows only 1024 processes/threads (`/sys/fs/cgroup/pids.max`). Chromium uses many, so e2e tests must open browser contexts through `newUser()` from `tests/e2e/helpers.js` and import `test` from there: its automatic fixture closes them after each test. Leaked contexts exhausted the limit once and crashed the whole session.
- Run long e2e or `make check` runs detached (`setsid nohup make check > dev/run/check.log 2>&1 &`) and poll the log, so a crash cannot take the session down.

## Architecture

**Three sibling folders**, the same names in the repo and on the server: `htdocs/` (webroot: `index.php` plus built assets), `app/` (PHP, outside the webroot; `PHPAD_APP_DIR` overrides) and `app_data/` (`config.php`, `phpad.sqlite`, `uploads/`; `PHPAD_DATA_DIR` overrides; gitignored). Deployment (`dev/deploy`) replaces `htdocs/` and `app/` and never touches `app_data/`. `README.md` is the operator's guide; keep it in step with config and deployment changes.

**Request flow:** nginx `try_files` sends everything to `htdocs/index.php` → `App::run()` loads the config with `Config::fromDataDir()` (`config.php` plus Docker's `overrides.json`; with APCu cached for 15 s by `App::configAndVersion()`, `PHPAD_CONFIG_CACHE_SECONDS=0` in the dev stack so tests see edits at once), opens SQLite (persistent under FPM; running pending migrations from `app/migrations/`, a check APCu remembers per folder mtime), and dispatches through the route table in `App::dispatch()`. Handlers throw `HttpError` for error responses; `Http::json()` sends and exits.

**Live sync:** the server never interprets the document.

- The browser (`frontend/src/sync.js`, `PadSync`) batches Yjs updates and POSTs them. PHP appends the bytes to the `updates` table (with APCu through `UpdateBuffer`: kept in APCu, written in batches about every 2 s, merged into every load), then publishes them on the nchan channel `pad_<id>`.
- Clients open the EventSource first and load in `onopen`; every reconnect calls `catchUp()` with `?after=<seq>`.
- Sequence numbers are global across pads, not contiguous per pad. `syncedSeq` therefore only advances from load responses, never from live messages.
- Checkpoints (full Yjs state plus plain text) are created by a browser after idle time. Storing one deletes the updates it covers and thins old checkpoints (`Thinning`). That is why `?after=` also returns the checkpoint when it covers updates the client has not seen.
- Cursors use the Yjs awareness protocol over the same channel and are never stored.

**nchan (`app/src/Nchan.php`):**

- `subscribe($channel)` answers with an `X-Accel-Redirect` to the internal `/_nchan_sub/` location and exits. Nothing may be output before it, and the auth check must come first.
- `publish($channel, $data)` POSTs JSON to `http://127.0.0.1:8090/pub` (or over the Unix socket in `NCHAN_PUB_SOCKET`, which the Docker image uses) with the `NCHAN_KEY` env var as `X-Pub-Key`. `lastStatus()`: 201 delivered, 202 stored but nobody listening, 403 wrong key, 400 bad channel name, 0 no connection.
- Channel names are `[A-Za-z0-9_-]{1,200}` and nchan prefixes them with the domain. nchan keeps the last 20 messages per channel for 5 minutes and loses them on restart, so it only delivers; SQLite is the source of truth (store first, then publish).

**Auth (`Auth`):** no sessions. The login cookie is `role.key_id.issued_at.mac`, with the HMAC keyed by `server_secret` and bound to the password hash used to log in. Removing that hash from `config.php` invalidates the cookie. The CSRF token is derived from the cookie MAC. The access level (`public`, `public-read`, `private`) applies to the whole server.

**Docker:** `Dockerfile`, `docker/` and `docker-compose.yml`; see DESIGN.md. Docker is not available in the dev container: check config changes with `nginx -t` / `php-fpm8.4 -t` on rewritten copies, and `docker/smoke-test.sh` against `make up`; CI builds and smoke-tests the real image.

**Rate limits:** `Counter` uses APCu when available, else the SQLite `counters` table.

## Conventions

- PHP: `declare(strict_types=1)`, PHP 8.4, no runtime Composer dependencies (Composer is dev-only), PHPStan level 8 must stay clean. Namespace `Phpad\`, one class per file in `app/src/` (tiny autoloader in `bootstrap.php`).
- SQL schema changes go in a new numbered file in `app/migrations/`. Migrations only add; they never drop data.
- Channel names are derived on the server (`pad_<id>`, `pres_<id>`), never taken from the client.
- Frontend: plain ES modules, no framework. Build DOM with `h()` from `dom.js` (text nodes only). Rendered Markdown goes through DOMPurify (`markdown.js`). Colors are CSS variables in `style.css`, with a dark set under `prefers-color-scheme`.
- End-to-end tests change `config.php` through `writeConfig()` in `tests/e2e/helpers.js` (base config + test defaults + changes), and `resetConfig()` runs before each test. Rate limits are off in e2e except in the test that checks them.
- A new config option needs: `Config` (property, validation, `KNOWN_KEYS`, `toArray()`, `template()` with a comment), and README's table.
- SQLite: bind integers with `PDO::PARAM_INT` when comparing against an expression without column affinity (`COALESCE(...)`, `MAX(...)`); `execute([...])` binds strings, and SQLite then compares as text.
