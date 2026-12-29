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
    // … uploads, history, delete_empty_pads_after_days, code_theme, send_delay_ms, rate_limits, each explained in the file
];
```

| Setting                        | Meaning                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `access`                       | Who may do what, for the whole server: `public` (anyone can read and edit), `public-read` (anyone can read, editing needs a password), `private` (reading and editing need a password).                                                                                                                                                                                                                                                                                                                                               |
| `server_secret`                | Signs the login cookies. Changing it logs out everyone. Keep it long and random.                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `passwords.user`               | Hashes of the passwords that allow editing. Several at once are fine.                                                                                                                                                                                                                                                                                                                                                                                                                                                                 |
| `passwords.admin`              | Hashes of admin passwords. Admins can also delete pads, and list and search all of them (others too, with `pad_list` and `pad_search`).                                                                                                                                                                                                                                                                                                                                                                                               |
| `pad_list`                     | Who sees the list of all pads: `admins` (default), `logged-in` (user or admin password), or `everyone` who may read (on a `private` site that is logged-in only). Deleting stays with admins.                                                                                                                                                                                                                                                                                                                                         |
| `pad_search`                   | Who may search the titles and text of all pads (in that list, and an [AI agent](mcp.md) with `search_pads`): `admins` (default), `logged-in` or `everyone`. Never more people than `pad_list` allows: `everyone` here with `admins` there means admins only.                                                                                                                                                                                                                                                                          |
| `tags`                         | Tags on pads, and a list of them on the start page that leads to the pads with a tag: `off` (default), `admins` (only admins set them) or `editors` (everyone who sees them sets them and creates new ones). Only people who may both see the list of all pads (`pad_list`) and edit pads (`access`) see tags. Switched off, set tags stay stored, unseen. See [Features](features.md#tags).                                                                                                                                          |
| `uploads.mode`                 | `off`: no image uploads. `on`: images are kept until their pad is deleted. `expire`: images are deleted after `ttl_days` days.                                                                                                                                                                                                                                                                                                                                                                                                        |
| `uploads.ttl_days`             | Lifetime of images in `expire` mode. Default 30.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `uploads.max_bytes`            | Largest accepted image. Default 5 MB. PHP's `upload_max_filesize` and nginx's `client_max_body_size` must allow at least this much.                                                                                                                                                                                                                                                                                                                                                                                                   |
| `history.*`                    | How long old versions are kept: all of them for `keep_all_days`, then one per day until `daily_days`, one per week until `weekly_days`, then one per month.                                                                                                                                                                                                                                                                                                                                                                           |
| `code_theme`                   | Default color scheme for code blocks: `dracula` (default), `github`, `one`, `solarized`, `nord`, `monokai` or `gruvbox`. Each comes in a light and a dark variant, following the page's light or dark mode. Everyone can pick their own under "Code colors" in a pad's status bar; that choice is stored in their browser and wins over this default.                                                                                                                                                                                 |
| `delete_empty_pads_after_days` | Deletes pads that have been empty for this many days, with their history: `0` (default) is off, otherwise at least `7`. Empty means no text, or only whitespace (also Unicode spaces and zero-width spaces). Counted from the pad's last change. The server never reads the edits themselves, so a pad counts as empty only when its text is known: nobody ever wrote in it, or its newest saved version is blank and nothing was typed after it. Runs with the [cleanup](installation.md#6-cron-jobs), and on about 1 % of requests. |
| `send_delay_ms`                | How long a browser collects keystrokes before it sends them, 0 to 2000 ms. Default 250. Others see each keystroke about this much later (still in its typing rhythm); shorter is snappier, longer means fewer requests and less CPU (on a Raspberry Pi 3 with 60 people typing: 100 ms 2.2 cores, 250 ms 1.0). See [Benchmark](benchmark.md#batch-window).                                                                                                                                                                            |
| `rate_limits`                  | Default `true`. Leave it on; it exists so the automated tests can switch it off.                                                                                                                                                                                                                                                                                                                                                                                                                                                      |

Uploading images always needs a password, even when `access` is `public`. Animated GIFs are not accepted (they would lose their animation), and images too large for PHP's `memory_limit` are refused with a message naming their size.

## Tools

All in `app/bin/`, run with `php` on the server (in Docker: `docker compose exec phpad php app/bin/…`):

| Command                                                                           | What it does                                                                                                                                                                                                                                    |
| --------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `init-config [--admin-password=…] [--user-password=…] [--access=…] [--uploads=…]` | Creates `config.php` with every option explained, unless one exists.                                                                                                                                                                            |
| `hash-password`                                                                   | Asks for a password and prints its hash for `config.php`.                                                                                                                                                                                       |
| `password-cycle [folder or host] <number>`                                        | Asks for a user password (or reads it from stdin, e.g. from cron), adds its hash to `config.php` and removes the oldest user passwords beyond `<number>`. With several tenants, give a tenant's host or folder.                                 |
| `check-config`                                                                    | Shows what phPad reads from the file and warns about misspelled settings (they are ignored otherwise; the warning also goes to the PHP error log).                                                                                              |
| `rewrite-config`                                                                  | Rewrites the file with the current values, every option explained and cleanly formatted, for example after hand edits or when a newer version added options. Keeps the old file as `config.php.bak` and lists settings it could not carry over. |
| `migrate`                                                                         | Applies database changes. Normally not needed: the first request after an update does it.                                                                                                                                                       |
| `cleanup`                                                                         | Housekeeping: expired images, old presentations, history thinning (the cron job).                                                                                                                                                               |

**Upgrading from an older version** that used `config.json`: phPad still reads it (and logs a warning). `rewrite-config` turns it into a commented `config.php` with the same values and keeps the old file as `config.json.bak`.

## Several sites on one installation

One installation can serve several sites (tenants), each with its own host name, settings, passwords, pads and images. Switch it on in `app_data/config.php`, which then holds nothing but the list of host names:

```php
return [
    'multitenant' => true,
    'tenants' => [
        'pad.example.com',
        'www.pad.example.com',
        'notes.example.org',
    ],
];
```

Each tenant has a folder in `app_data/` named exactly like its host, with the usual `config.php`, `phpad.sqlite` and `uploads/`:

```
app_data/
├── config.php                 the list above
├── pad.example.com/           config.php, phpad.sqlite, uploads/
├── www.pad.example.com -> pad.example.com
└── notes.example.org/
```

- **Create a tenant** with `php app/bin/init-config app_data/notes.example.org`, add its host to the list, and point the web server's `server_name` (and the TLS certificate) at it.
- **A second name for the same site** is a symlink to its folder (or a folder with just a symlinked `config.php`). phPad identifies a tenant by the real path of its `config.php`, so both names share one database, one write buffer and the same live updates. Logins are per host name, though: the browser keeps the login cookie for the name it was set on.
- **Logins belong to one site.** A login cookie is signed with the tenant's tag as well, so it is worthless on any other tenant, even one made by copying a `config.php` (same secret, same passwords). Still give each tenant its own secret: `init-config` does.
- **Host names** in the list are written in lowercase, without port or trailing dot. phPad lowercases the `Host` header of each request and removes the port and a trailing dot, then looks for it in the list. A host that is not listed gets a plain 404, without phPad looking at any folder; one that is listed but has no `config.php` gets an error page and a line in the error log. With nginx, pass the host as `fastcgi_param HTTP_HOST $host;` (as in [Installation](installation.md#3-nginx) and the Docker image): over HTTP/3 browsers send no `Host` header, only `:authority`, and without that line every such request is an unknown host.
- **`config.php` of the data folder** may then hold only `multitenant` and `tenants`. Settings in a tenant's `config.php` apply to that tenant only; nothing is inherited. `multitenant => false` (or no such key) is the normal single site.
- **Tools:** `check-config`, `migrate` and `cleanup` given the data folder (or no folder) handle every tenant, each folder once. `init-config`, `rewrite-config`, `check-config` and `password-cycle` given a tenant's folder handle that tenant; `password-cycle` also takes its host. `rewrite-config` refuses the list file.
- **Shared between tenants:** APCu memory (the write buffers of all tenants; size `apc.shm_size` for all of them), the PHP-FPM workers, and nchan. Rate limit counters and live channels carry a tag of the tenant, so they never mix.
- **Docker:** the `PHPAD_*` settings variables (`overrides.json`) apply to a single site only; with several tenants they are ignored, and `check-config` warns about them. The container's nginx answers every host name; it flushes and cleans up each tenant.

**Turning a single site into a tenant:** stop PHP-FPM (so the write buffer is written back), move `config.php`, `phpad.sqlite*` and `uploads/` from `app_data/` into `app_data/<host>/`, write the list above as `app_data/config.php`, start PHP-FPM again.

## Environment variables

Set in the PHP-FPM pool (`env[NAME] = value`), or for Docker in `docker-compose.yml`.

| Variable                                                                                                                                                                                              | Meaning                                                                                                                                                          |
| ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `NCHAN_KEY`                                                                                                                                                                                           | The publish key of the domain (required, secret). Docker generates one per start.                                                                                |
| `PHPAD_APP_DIR`                                                                                                                                                                                       | Where `app/` is, if not next to the webroot.                                                                                                                     |
| `PHPAD_DATA_DIR`                                                                                                                                                                                      | Where `app_data/` is, if not next to the webroot. With several tenants, the folder with the list.                                                                |
| `NCHAN_PUB_SOCKET`                                                                                                                                                                                    | Publish to nchan over this Unix socket instead of TCP `127.0.0.1:8090` (see [Installation](installation.md#4-php-fpm-pool)). Set in the Docker image.            |
| `PHPAD_CONFIG_CACHE_SECONDS`                                                                                                                                                                          | How long the config is cached in APCu. Default 15; 0 reads it on every request.                                                                                  |
| `PHPAD_WRITE_BUFFER_SECONDS`                                                                                                                                                                          | How long new edits wait in APCu before they are written to the database together. Default 2; 0 writes each edit at once. See [Storage](storage.md#write-buffer). |
| `PHPAD_ADMIN_PASSWORD`, `PHPAD_USER_PASSWORD`, `PHPAD_ACCESS`, `PHPAD_PAD_LIST`, `PHPAD_PAD_SEARCH`, `PHPAD_UPLOADS`, `PHPAD_CODE_THEME`, `PHPAD_SEND_DELAY_MS`, `PHPAD_DELETE_EMPTY_PADS_AFTER_DAYS` | Docker only: applied at every start through `overrides.json` (see [Docker](docker.md)).                                                                          |

## How the config is read

For developers; see also [Architecture](architecture.md).

- `app/bin/init-config` writes the file from `Config::template()`. `Config::fromDataDir()` reads it; `opcache_invalidate()` before the `require` makes edits apply, also with `opcache.validate_timestamps=0`. A syntax error becomes "config.php line N: …".
- With APCu, `App::configAndVersion()` keeps the loaded config (including `server_secret` and the password hashes; see [APCu and other users](installation.md#apcu-and-other-users)) and the version fingerprint for 15 s (`PHPAD_CONFIG_CACHE_SECONDS`; 0 in the dev stack, where the tests rewrite the config) without looking at the files. Compiling `config.php` again plus the fingerprint would cost about a fifth of a keystroke's CPU time on a Raspberry Pi. Config edits, revoked passwords and deploys therefore take up to 15 s to apply.
- `overrides.json` next to it is machine-written (the Docker entrypoint, from `PHPAD_*` variables) and wins over `config.php`; password lists are combined. So no tool ever rewrites the commented file.
- Unknown keys produce warnings (`check-config`, and the PHP log on page loads).
- A new option needs: `Config` (property, validation, `KNOWN_KEYS`, `toArray()`, `template()` with a comment), and the table above.
- `multitenant` is the exception: it is not in `template()`, since it belongs only in the list file. `Tenants::hosts()` reads that file (cached in APCu like the config, `App::tenantHosts()`); without the word `multitenant` in it, the file is not even compiled, so a single site without APCu does not pay for the check. `App::run()` then resolves the host to the tenant's real folder (`Tenants::dataDir()`), which keys everything else: the database, APCu entries (config cache, write buffer, migration check), the rate limit counters (`Counter` scope) and the nchan channel names (`Tenants::tag()`).
