# Development

Read [Architecture](architecture.md) and the pages linked there before changing behaviour, and update them when a decision changes. [Installation](installation.md) and [Configuration](configuration.md) are the operator's guide; keep them in step with config and deployment changes.

## Commands

Everything goes through the Makefile (`make` lists the targets):

```bash
make install        # Composer + npm dev tools, pretty-php PHAR, enables the pre-commit hook
make build          # bundle frontend/src -> htdocs/assets (not in git; up, test-e2e and deploy run it)
make up / make down # local stack on http://localhost:8080 (passwords: user / admin)
make check          # everything: analyse + format-check + test (PHPUnit, Node and e2e)
make pre-commit     # what the git hook runs: like check, without the e2e tests (CI runs them)
make analyse        # lint-php, stan (PHPStan level 8), rector-check, eslint
make test-php       # PHPUnit;  vendor/bin/phpunit --filter 'AuthTest::testAccessLevels' for one test
make test-js        # Node tests of the browser's sync logic (tests/js/)
make test-e2e       # Playwright, starts its own stack on :8181;  npx playwright test -g "presenter" for one
make fix            # applies Rector, then formats (pretty-php for PHP, Prettier for the rest)
make deploy         # build, then rsync app/ and htdocs/ to DEPLOY_DIR (see Installation)
make release-archive  # dist/phPad-<version>.tar.gz for the tag on HEAD (CI does this for releases)
make test-connector # the MCP connector's Go tests, also against its own stack on :8182 (needs Go 1.26)
make connector      # dist/phpad-mcp-<os>-<arch> for every platform (CI does this for releases)
make connector-js   # rebundle Yjs for the connector after updating yjs (connector-check fails until then)
```

- Go is needed only for the connector ([AI agents](mcp.md)): without it, `analyse` skips `connector-check` and `test-e2e` skips the connector's test; `make test` runs `test-connector` and needs it.
- `make check` never changes source files (`test-e2e` rebuilds `htdocs/assets`, which is not in git). After editing code, run `make fix` before committing, or the pre-commit hook fails on `rector-check` / `format-check`.
- pretty-php is a downloaded PHAR in `tools/` (pinned version and SHA-256 in the Makefile), because its Composer package conflicts with PHPUnit 12.
- Prettier only sees files git knows (committed or staged), so untracked notes are left alone; `git add` a new file before `make fix`, or it stays unformatted until the hook complains. It skips `composer.json` and `package.json`, because Composer and npm write them.

## Local stack

All as a normal user, with no root needed once the packages are installed (`nginx libnginx-mod-nchan php8.4-fpm php8.4-sqlite3 php8.4-gd php8.4-mbstring php8.4-apcu`):

- `dev/up` writes nginx and php-fpm configs from templates into `dev/run/`, starts nginx on `127.0.0.1:8080` plus the nchan publish server on `127.0.0.1:8090`, and php-fpm on a Unix socket, and creates `app_data/` with a test `config.php`. `dev/down` stops everything.
- `dev/up` stops any running dev stack first, so the e2e run and a manual `dev/up` cannot run at the same time (both need port 8090).
- `dev/nginx/nchan.conf` and `dev/nginx/nchan-sub.conf` are verbatim copies of the production configs. Keep them unchanged; local differences belong in the `*.template` files. The only change `dev/up` makes is the `include` path of the key file, rewritten to `dev/run/`; the key file maps the dev key to `localhost`, the vhost's `server_name`.
- The nchan module creates `/var/lib/nginx/body` at startup regardless of config; that folder must exist and be writable (the container image does this).
- The dev PHP-FPM pool sets `PHPAD_CONFIG_CACHE_SECONDS=0`, because the tests rewrite the config and need it to apply at once.

## Frontend

- Plain ES modules, no framework, bundled with esbuild (`frontend/build.mjs`). Frontend changes are not visible until `make build`.
- `htdocs/assets/` is build output and gitignored; `make deploy` builds it before uploading, and without it the PHP shell answers 503 with a hint.
- Built files carry content hashes, so nginx can serve `/assets/` with a one-year `immutable` cache; `htdocs/assets/manifest.json` tells `App::shell()` the current entry script and stylesheet.
- The start page loads only a small entry script and its own view. The editor views are lazy-loaded chunks (the start page preloads them when the browser is idle). A tab still running an older build may request a chunk that a deploy removed; it then reloads once.
- Views import `navigate` from `router.js`, never from `main.js`, because importing `main.js` would copy the stylesheet into every chunk.
- Build DOM with `h()` from `dom.js` (text nodes only). Rendered Markdown goes through DOMPurify (`markdown.js`). Colors are CSS variables in `style.css`, with a dark set for `prefers-color-scheme` and for the chosen theme (`data-theme`, see [Features](features.md#look)).

## Conventions

- PHP: `declare(strict_types=1)`, PHP 8.4, no runtime Composer dependencies (Composer is dev-only, `vendor/` is never deployed), PHPStan level 8 must stay clean. Namespace `Phpad\`, one class per file in `app/src/` (tiny autoloader in `bootstrap.php`).
- Handlers throw `HttpError` for error responses; `Http::json()` sends and exits.
- SQL schema changes go in a new numbered file in `app/migrations/`. Migrations never lose data; a table that changes shape is rebuilt with its rows copied over.
- Channel names are derived on the server, never taken from the client.
- A new config option needs: `Config` (property, validation, `KNOWN_KEYS`, `toArray()`, `template()` with a comment), and the table in [Configuration](configuration.md).
- When a Markdown feature is added, add it to `frontend/src/help.md` (the `/help` guide) and to [Writing](writing.md).
- SQLite: bind integers with `PDO::PARAM_INT` when comparing against an expression without column affinity (`COALESCE(...)`, `MAX(...)`); `execute([...])` binds strings, and SQLite then compares as text.

## Tests

- **PHPUnit** (`tests/php/`): APCu is off in the CLI and `apc.enable_cli` cannot be set at runtime, so the tests of the APCu caches and the write buffer run their cases in a separate `php -d apc.enable_cli=1` process. `MultitenantTest` runs `htdocs/index.php` in PHP's built-in server (also with APCu) and talks HTTP to it with chosen `Host` headers: separate pads, logins, live channels and rate limits per site, aliases as one site, unknown hosts refused.
- **Node** (`tests/js/`, `make test-js`, Node's built-in test runner, no extra dependency): the browser's sync decisions with Yjs alone, deterministically (which update reaches whom is up to the test, no timing). Logic worth testing this way lives in its own module without browser APIs, like `frontend/src/recovery.js`.
- **Playwright** (`tests/e2e/`, Chromium, several browser contexts in one test). They change `config.php` through `writeConfig()` in `tests/e2e/helpers.js` (base config + test defaults + changes), and `resetConfig()` runs before each test. Rate limits are off in e2e except in the test that checks them.
- `tests/e2e/persistence.spec.js` restarts the whole stack (`restartServer()`: the flush request from [Operation](operations.md), then `dev/down` and `dev/up` on the same data) after closing every browser, so nothing can come back from an open tab, and checks pads, history, images and the admin list. A restart right after typing without the flush request loses the last edits (the write buffer), which is why the helper sends it.
- e2e tests must open browser contexts through `newUser()` from `tests/e2e/helpers.js` and import `test` from there: its automatic fixture closes them after each test. Chromium uses many processes, and in a container with a process limit (`/sys/fs/cgroup/pids.max`), leaked contexts can exhaust it and crash the whole session.
- Run long e2e or `make check` runs detached (`setsid nohup make check > dev/run/check.log 2>&1 &`) and poll the log, so a crash cannot take the session down.
- Docker is not needed for development: check config changes with `nginx -t` / `php-fpm8.4 -t` on rewritten copies, and `docker/smoke-test.sh` against `make up`; CI builds and smoke-tests the real image.
- **Load test:** `dev/loadtest.mjs`, see [Live sync](sync.md#load-test).

## CI

GitHub Actions on `schorsch3000/phpad`, three workflows:

- `ci.yml`:
    - `php`: `make lint-php stan rector-check format-check-php test-php`
    - `frontend`: `make eslint format-check-js test-js build connector-check`
    - `e2e`: installs nginx, nchan, PHP-FPM, Chromium and Go, runs `make test-e2e test-connector` as a normal user, and uploads the Playwright report when it fails
- `docker.yml`: builds the image, runs `docker/smoke-test.sh` against it, and pushes `ghcr.io/<owner>/phpad` (amd64 + arm64) from main and version tags
- `release.yml`: on a version tag `v1.2.3`, builds `phPad-1.2.3.tar.gz` with `dev/release-archive` and the connector for every platform (`make connector`, checksums in `phpad-mcp.sha256`), and publishes them as a GitHub release, the tag's CHANGELOG section as notes (relative links rewritten to the files at the tag). The archive holds what `dev/deploy` copies: the files git tracks in `app/` and `htdocs/`, plus the built `htdocs/assets/`. It is reproducible: sorted, fixed owner and time, and the commit as the frontend's build id (`PHPAD_BUILD_ID`); the script refuses uncommitted changes in the sources (`ALLOW_DIRTY=1` overrides)
