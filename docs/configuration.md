# Configuration

## `config.php`

`app_data/config.php` (in Docker: `data/config.php`) is a PHP file that returns an array. `php app/bin/init-config` writes it with **every option, its default and an explanation**, so the file documents itself; the table below is a summary. Edit it with any editor; changes apply without a restart, within 15 seconds (with APCu, phPad caches the config that long; without APCu it reads the file on every request). A syntax error makes phPad answer with an error page and log the line number.

```php
return [
    // Who may do what, for the whole server: 'public', 'public-read' or 'private'
    'access' => 'public-read',
    // Password hashes: create one with `php app/bin/hash-password` and paste it in quotes.
    'passwords' => [
        'user' => [],
        'admin' => [
            '$2y$12$…',
        ],
    ],
    // … uploads, history, code_theme, send_delay_ms, rate_limits, each explained in the file
];
```

| Setting             | Meaning                                                                                                                                                                                                                                                                                                                                                    |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `access`            | Who may do what, for the whole server: `public` (anyone can read and edit), `public-read` (anyone can read, editing needs a password), `private` (reading and editing need a password).                                                                                                                                                                    |
| `server_secret`     | Signs the login cookies. Changing it logs out everyone. Keep it long and random.                                                                                                                                                                                                                                                                           |
| `passwords.user`    | Hashes of the passwords that allow editing. Several at once are fine.                                                                                                                                                                                                                                                                                      |
| `passwords.admin`   | Hashes of admin passwords. Admins can also list, search and delete all pads.                                                                                                                                                                                                                                                                               |
| `uploads.mode`      | `off`: no image uploads. `on`: images are kept until their pad is deleted. `expire`: images are deleted after `ttl_days` days.                                                                                                                                                                                                                             |
| `uploads.ttl_days`  | Lifetime of images in `expire` mode. Default 30.                                                                                                                                                                                                                                                                                                           |
| `uploads.max_bytes` | Largest accepted image. Default 5 MB. PHP's `upload_max_filesize` and nginx's `client_max_body_size` must allow at least this much.                                                                                                                                                                                                                        |
| `history.*`         | How long old versions are kept: all of them for `keep_all_days`, then one per day until `daily_days`, one per week until `weekly_days`, then one per month.                                                                                                                                                                                                |
| `code_theme`        | Default color scheme for code blocks: `dracula` (default), `github`, `one`, `solarized`, `nord`, `monokai` or `gruvbox`. Each comes in a light and a dark variant, following the page's light or dark mode. Everyone can pick their own under "Code colors" in a pad's status bar; that choice is stored in their browser and wins over this default.      |
| `send_delay_ms`     | How long a browser collects keystrokes before it sends them, 0 to 2000 ms. Default 250. Others see each keystroke about this much later (still in its typing rhythm); shorter is snappier, longer means fewer requests and less CPU (on a Raspberry Pi 3 with 60 people typing: 100 ms 2.2 cores, 250 ms 1.0). See [Benchmark](benchmark.md#batch-window). |
| `rate_limits`       | Default `true`. Leave it on; it exists so the automated tests can switch it off.                                                                                                                                                                                                                                                                           |

Uploading images always needs a password, even when `access` is `public`. Animated GIFs are not accepted (they would lose their animation), and images too large for PHP's `memory_limit` are refused with a message naming their size.

## Tools

All in `app/bin/`, run with `php` on the server (in Docker: `docker compose exec phpad php app/bin/…`):

| Command                                                                           | What it does                                                                                                                                                                                                                                    |
| --------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `init-config [--admin-password=…] [--user-password=…] [--access=…] [--uploads=…]` | Creates `config.php` with every option explained, unless one exists.                                                                                                                                                                            |
| `hash-password`                                                                   | Asks for a password and prints its hash for `config.php`.                                                                                                                                                                                       |
| `check-config`                                                                    | Shows what phPad reads from the file and warns about misspelled settings (they are ignored otherwise; the warning also goes to the PHP error log).                                                                                              |
| `rewrite-config`                                                                  | Rewrites the file with the current values, every option explained and cleanly formatted, for example after hand edits or when a newer version added options. Keeps the old file as `config.php.bak` and lists settings it could not carry over. |
| `migrate`                                                                         | Applies database changes. Normally not needed: the first request after an update does it.                                                                                                                                                       |
| `cleanup`                                                                         | Housekeeping: expired images, old presentations, history thinning (the cron job).                                                                                                                                                               |

**Upgrading from an older version** that used `config.json`: phPad still reads it (and logs a warning). `rewrite-config` turns it into a commented `config.php` with the same values and keeps the old file as `config.json.bak`.

## Environment variables

Set in the PHP-FPM pool (`env[NAME] = value`), or for Docker in `docker-compose.yml`.

| Variable                                                                                                                  | Meaning                                                                                                                                                          |
| ------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `NCHAN_KEY`                                                                                                               | The publish key of the domain (required, secret). Docker generates one per start.                                                                                |
| `PHPAD_APP_DIR`                                                                                                           | Where `app/` is, if not next to the webroot.                                                                                                                     |
| `PHPAD_DATA_DIR`                                                                                                          | Where `app_data/` is, if not next to the webroot.                                                                                                                |
| `NCHAN_PUB_SOCKET`                                                                                                        | Publish to nchan over this Unix socket instead of TCP `127.0.0.1:8090` (see [Installation](installation.md#4-php-fpm-pool)). Set in the Docker image.            |
| `PHPAD_CONFIG_CACHE_SECONDS`                                                                                              | How long the config is cached in APCu. Default 15; 0 reads it on every request.                                                                                  |
| `PHPAD_WRITE_BUFFER_SECONDS`                                                                                              | How long new edits wait in APCu before they are written to the database together. Default 2; 0 writes each edit at once. See [Storage](storage.md#write-buffer). |
| `PHPAD_ADMIN_PASSWORD`, `PHPAD_USER_PASSWORD`, `PHPAD_ACCESS`, `PHPAD_UPLOADS`, `PHPAD_CODE_THEME`, `PHPAD_SEND_DELAY_MS` | Docker only: applied at every start through `overrides.json` (see [Docker](docker.md)).                                                                          |

## How the config is read

For developers; see also [Architecture](architecture.md).

- `app/bin/init-config` writes the file from `Config::template()`. `Config::fromDataDir()` reads it; `opcache_invalidate()` before the `require` makes edits apply, also with `opcache.validate_timestamps=0`. A syntax error becomes "config.php line N: …".
- With APCu, `App::configAndVersion()` keeps the loaded config (including `server_secret` and the password hashes; see [APCu and other users](installation.md#apcu-and-other-users)) and the version fingerprint for 15 s (`PHPAD_CONFIG_CACHE_SECONDS`; 0 in the dev stack, where the tests rewrite the config) without looking at the files. Compiling `config.php` again plus the fingerprint would cost about a fifth of a keystroke's CPU time on a Raspberry Pi. Config edits, revoked passwords and deploys therefore take up to 15 s to apply.
- `overrides.json` next to it is machine-written (the Docker entrypoint, from `PHPAD_*` variables) and wins over `config.php`; password lists are combined. So no tool ever rewrites the commented file.
- Unknown keys produce warnings (`check-config`, and the PHP log on page loads).
- A new option needs: `Config` (property, validation, `KNOWN_KEYS`, `toArray()`, `template()` with a comment), and the table above.
