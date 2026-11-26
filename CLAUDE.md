# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

phPad is a self-hosted, HedgeDoc-like collaborative Markdown editor: plain PHP + SQLite on the server, nginx + nchan for live push, Yjs + CodeMirror 6 in the browser. `DESIGN.md` holds the design decisions (sync model, auth, history, uploads, presentations, endpoints, data model). Read it before changing behaviour and update it when a decision changes. `idea.md` is the original brief; `nchan-setup/` is the reference kit the `Nchan` class comes from.

## Commands

```bash
composer install && npm ci          # dev tools (PHPUnit, PHPStan, esbuild, Playwright)
npm run build                       # bundle frontend/src -> htdocs/assets (committed; CI fails if stale)
npm run watch                       # rebuild on change, with source maps
vendor/bin/phpunit                  # PHP unit tests
vendor/bin/phpunit --filter AuthTest            # one class; --filter 'AuthTest::testAccessLevels' for one test
vendor/bin/phpstan analyse --memory-limit=512M  # level 8
dev/up / dev/down                   # local stack on http://localhost:8080 (passwords: user / admin)
npx playwright test                 # end-to-end; starts its own stack on :8181 via dev/up
npx playwright test -g "presenter"  # one end-to-end test by name
```

- `dev/up` runs nginx (with nchan) and php-fpm as the current user, with configs rendered into `dev/run/`. It stops any running dev stack first, so the e2e run and a manual `dev/up` cannot run at the same time (both need the nchan publish port 8090).
- The nchan module creates `/var/lib/nginx/body` at startup regardless of config; that folder must exist and be writable (the container image does this).
- `dev/nginx/nchan.conf` and `dev/nginx/nchan-sub.conf` are verbatim copies of the production configs. Keep them unchanged; local differences belong in the `*.template` files.
- Frontend changes are not visible until `npm run build`, and the built `htdocs/assets/` must be committed with them. Built files carry content hashes; `htdocs/assets/manifest.json` tells `App::shell()` the current entry script and stylesheet. The editor views are lazy-loaded chunks (the start page preloads them). Views import `navigate` from `router.js`, never from `main.js`, because importing `main.js` would copy the stylesheet into every chunk.
- The dev container allows only 1024 processes/threads (`/sys/fs/cgroup/pids.max`). Chromium uses many, so e2e tests must open browser contexts through `newUser()` from `tests/e2e/helpers.js` and import `test` from there: its automatic fixture closes them after each test. Leaked contexts exhausted the limit once and crashed the whole session.
- Run long e2e runs detached (`setsid nohup npx playwright test > dev/run/e2e.log 2>&1 &`) and poll the log, so a crash cannot take the session down.

## Architecture

**Three sibling folders**, the same names in the repo and on the server: `htdocs/` (webroot: `index.php` plus built assets), `app/` (PHP, outside the webroot; `PHPAD_APP_DIR` overrides) and `app_data/` (`config.json`, `phpad.sqlite`, `uploads/`; `PHPAD_DATA_DIR` overrides; gitignored). Deployment (`dev/deploy`) replaces `htdocs/` and `app/` and never touches `app_data/`. `README.md` is the operator's guide; keep it in step with config and deployment changes.

**Request flow:** nginx `try_files` sends everything to `htdocs/index.php` → `App::run()` loads `config.json` (on every request, so config edits apply at once), opens SQLite (running pending migrations from `app/migrations/`), and dispatches through the route table in `App::dispatch()`. Handlers throw `HttpError` for error responses; `Http::json()` sends and exits.

**Live sync:** the server never interprets the document.
- The browser (`frontend/src/sync.js`, `PadSync`) batches Yjs updates and POSTs them. PHP appends the bytes to the `updates` table, then publishes them on the nchan channel `pad_<id>`.
- Clients open the EventSource first and load in `onopen`; every reconnect calls `catchUp()` with `?after=<seq>`.
- Sequence numbers are global across pads, not contiguous per pad. `syncedSeq` therefore only advances from load responses, never from live messages.
- Checkpoints (full Yjs state plus plain text) are created by a browser after idle time. Storing one deletes the updates it covers and thins old checkpoints (`Thinning`). That is why `?after=` also returns the checkpoint when it covers updates the client has not seen.
- Cursors use the Yjs awareness protocol over the same channel and are never stored.

**Auth (`Auth`):** no sessions. The login cookie is `role.key_id.issued_at.mac`, with the HMAC keyed by `server_secret` and bound to the password hash used to log in. Removing that hash from `config.json` invalidates the cookie. The CSRF token is derived from the cookie MAC. The access level (`public`, `public-read`, `private`) applies to the whole server.

**Rate limits:** `Counter` uses APCu when available, else the SQLite `counters` table.

## Conventions

- PHP: `declare(strict_types=1)`, PHP 8.4, no runtime Composer dependencies (Composer is dev-only), PHPStan level 8 must stay clean. Namespace `Phpad\`, one class per file in `app/src/` (tiny autoloader in `bootstrap.php`).
- SQL schema changes go in a new numbered file in `app/migrations/`. Migrations only add; they never drop data.
- Channel names are derived on the server (`pad_<id>`, `pres_<id>`), never taken from the client.
- Frontend: plain ES modules, no framework. Build DOM with `h()` from `dom.js` (text nodes only). Rendered Markdown goes through DOMPurify (`markdown.js`). Colors are CSS variables in `style.css`, with a dark set under `prefers-color-scheme`.
- End-to-end tests change `config.json` through `writeConfig()` in `tests/e2e/helpers.js` (base config + test defaults + changes), and `resetConfig()` runs before each test. Rate limits are off in e2e except in the test that checks them.
- SQLite: bind integers with `PDO::PARAM_INT` when comparing against an expression without column affinity (`COALESCE(...)`, `MAX(...)`); `execute([...])` binds strings, and SQLite then compares as text.
