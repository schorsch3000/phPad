# phPad

A self-hosted, collaborative Markdown editor for small teams: several people edit the same pad at the same time and see each other's cursors. Pads have a live preview, a version history and a presentation mode. phPad is plain PHP with SQLite; live updates go through nginx with the nchan module.

This README is for the person who installs and runs phPad. Developers should read `CLAUDE.md` and `DESIGN.md`.

## What you need

- **nginx with the nchan module.** The vhost must include `snippets/nchan-sub.conf`, and the publish key for your domain must be set up. Usually the server admin has done this already.
- **PHP 8.4 with PHP-FPM** and the extensions `pdo_sqlite`, `gd` (with PNG, JPEG, GIF and WebP support), `curl` and `mbstring`.
- **Recommended: APCu** (`php8.4-apcu`). Rate limiting uses it instead of the database; without it the limits still work, at the cost of extra SQLite writes, which matters with more than a handful of people.
- **SSH access with rsync**, for deploying from a checkout of this repository.
- **On the machine you deploy from:** `make`, Node.js 20+ and npm. The deploy builds the JavaScript and CSS there; the built files are not part of the repository.

No Node.js, Composer or other tools are needed on the server.

## Folder layout

phPad uses three folders next to each other:

```
/home/user/domains/pad.example.com/
├── htdocs/     the webroot: index.php and the built JavaScript/CSS. Replaced on every deploy.
├── app/        the PHP code, outside the webroot. Replaced on every deploy.
└── app_data/   config.php, the database (phpad.sqlite) and uploaded images. Deploys never touch it.
```

With this layout phPad finds everything on its own. If your folders live elsewhere, set `PHPAD_APP_DIR` and/or `PHPAD_DATA_DIR` in the PHP-FPM pool (see below).

**`app_data/` holds everything that matters: back it up (see [Backups](#backups)).** It must not be inside the webroot.

## Installation

### 1. Copy the files

From a checkout of this repository, on your own machine:

```bash
cat > dev/deploy.env <<'EOF'
DEPLOY_HOST=user@server.example.com
DEPLOY_DIR=/home/user/domains/pad.example.com
EOF
make deploy
```

This builds the frontend (installing the npm packages on first use) and copies `htdocs/` and `app/` into `DEPLOY_DIR`. Instead of `dev/deploy.env` you can also set `DEPLOY_HOST` and `DEPLOY_DIR` as environment variables, for example in a direnv `.envrc`. A relative `DEPLOY_DIR` is taken from the remote user's home folder. Without the script, run `make build` first and then copy the two folders any other way.

### 2. nginx

The vhost's webroot is `htdocs/`. Everything that is not a file goes to `index.php`:

```nginx
server {
    server_name pad.example.com;
    root /home/user/domains/pad.example.com/htdocs;
    index index.php;

    client_max_body_size 25m;           # at least the largest image upload you allow

    location / {
        try_files $uri /index.php$is_args$args;
    }

    # Built files have a content hash in their name and never change: cache them for a year.
    location /assets/ {
        expires 1y;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.4-fpm-pad.sock;
    }

    include snippets/nchan-sub.conf;
}
```

The `/assets/` block is optional, but without it browsers re-check the JavaScript on every visit.

### 3. PHP-FPM pool

```ini
env[NCHAN_KEY] = <the publish key of this domain>
; only needed if the folders are not next to each other:
; env[PHPAD_APP_DIR]  = /path/to/app
; env[PHPAD_DATA_DIR] = /path/to/app_data
; optional, if nginx serves the publish location on a Unix socket (see below):
; env[NCHAN_PUB_SOCKET] = /run/nchan/pub.sock

php_admin_value[upload_max_filesize] = 20M
php_admin_value[post_max_size] = 25M
```

`NCHAN_KEY` is a secret. Never put it in `config.php` or anywhere in the webroot.

phPad publishes every edit and cursor move to nchan with an HTTP request to `127.0.0.1:8090`, one new TCP connection each. On small machines with a firewall that tracks connections (Docker sets one up), the kernel's table of tracked connections can fill up under load, and live updates then stop for a while. If you run nginx yourself, you can let it serve the publish location on a Unix socket as well and set `NCHAN_PUB_SOCKET`: copy the `server` block of `docker/nchan-pub-socket.conf` into the http level of your nginx config. The Docker image does this already.

### 4. Create the configuration

On the server:

```bash
cd /home/user/domains/pad.example.com
php app/bin/init-config            # creates app_data/config.php: every option, explained
php app/bin/hash-password          # asks for a password, prints its hash
```

Run `hash-password` once for each password you want, and paste the hashes into `app_data/config.php` (the comments in the file say where; see also the next section). `init-config --admin-password=…` does this in one step. `php app/bin/check-config` shows what phPad reads from the file and warns about misspelled settings (they are ignored otherwise; the warning also goes to the PHP error log). phPad picks up changes without a restart: within 15 seconds when APCu is installed (it caches the config that long), otherwise on the next request.

Make sure the PHP-FPM user can write to `app_data/`. phPad creates the database and the `uploads/` folder there.

### 5. Housekeeping cron job

```cron
*/15 * * * * php /home/user/domains/pad.example.com/app/bin/cleanup
```

The job deletes expired images and old presentations, and thins out old history versions. phPad also does this on about 1 % of requests, so the cron job is a safety net for quiet servers.

With APCu, phPad keeps new edits in memory for about 2 seconds and then writes them to the database together, which saves most of the database work (`PHPAD_WRITE_BUFFER_SECONDS` in the PHP-FPM pool changes the 2 seconds; 0 writes every edit at once). Any request writes back what is still waiting, so add a request once a minute as a safety net (the Docker image's health check does this already):

```cron
* * * * * curl -fsS -o /dev/null https://pad.example.com/api/me
```

The price: if PHP-FPM restarts or crashes, the edits of the last seconds are lost.

### 6. Check

Open the site, log in with a password, create a pad, and open it in a second browser (or a private window). Typing in one window should show up in the other immediately.

## Docker

Instead of the manual installation above, phPad also runs as a single container (nginx with nchan, PHP-FPM and SQLite inside):

```bash
mkdir phpad && cd phpad
curl -O https://raw.githubusercontent.com/schorsch3000/phpad/main/docker-compose.yml
echo 'PHPAD_ADMIN_PASSWORD=choose-a-long-password' > .env
docker compose up -d
```

Then open http://localhost:8080 and log in with that password. To build the image yourself from a checkout, use `docker compose up -d --build`.

- **Settings** from the environment (in `docker-compose.yml` or `.env`) are applied at every start:
    - `PHPAD_ADMIN_PASSWORD` (required), `PHPAD_USER_PASSWORD` (optional): valid in addition to the hashes in `config.php`; they are kept in `data/overrides.json`, which the container rewrites at every start
    - `PHPAD_ACCESS` (`public`, `public-read`, `private`), `PHPAD_UPLOADS` (`off`, `on`, `expire`), `PHPAD_CODE_THEME`
- **Everything else** is in `data/config.php` next to `docker-compose.yml` (every option explained in the file itself) (mounted as `/data`, together with the database and the images). Check it with `docker compose exec phpad php app/bin/check-config`. The container makes the folder belong to the web server user (uid 33).
- **HTTPS:** put a reverse proxy in front (Caddy, Traefik, nginx) that sends `X-Forwarded-Proto` and `X-Forwarded-For`. Live updates are Server-Sent Events: the proxy must not buffer responses (Caddy and Traefik don't; for nginx as proxy, the container marks the live connection with `X-Accel-Buffering: no`).
- **Updates:** `docker compose pull && docker compose up -d`. Open browser tabs reload by themselves.
- **Backups:** copy the `data` folder, ideally with the container stopped for a consistent database copy: `docker compose stop && tar czf phpad-data.tgz data && docker compose start`.
- The image logs to stdout (`docker compose logs`) and runs the housekeeping every 15 minutes itself.

## Configuration (`app_data/config.php`)

`config.php` is a PHP file that returns an array. `init-config` writes it with **every option, its default and an explanation**, so the file documents itself; the table below is a summary. Edit it with any editor; changes apply without a restart, within 15 seconds (with APCu, phPad caches the config that long; without APCu it reads the file on every request). `PHPAD_CONFIG_CACHE_SECONDS` in the PHP-FPM pool changes the 15 seconds; 0 turns the cache off. A syntax error makes phPad answer with an error page and log the line number; `php app/bin/check-config` checks the file and warns about misspelled settings.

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
    // … uploads, history, code_theme, rate_limits, each explained in the file
];
```

**Tidying up:** `php app/bin/rewrite-config` rewrites the file with the current values, every option explained and cleanly formatted, for example after hand edits or when a newer phPad version has added options. The previous file is kept as `config.php.bak`; settings it cannot carry over (unknown or misspelled) are listed.

**Upgrading from an older version** that used `config.json`: phPad still reads it (and logs a warning). The same `php app/bin/rewrite-config` turns it into a commented `config.php` with the same values and keeps the old file as `config.json.bak`.

| Setting             | Meaning                                                                                                                                                                                                                                                                                                                                    |
| ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `access`            | Who may do what, for the whole server: `public` (anyone can read and edit), `public-read` (anyone can read, editing needs a password), `private` (reading and editing need a password).                                                                                                                                                    |
| `server_secret`     | Signs the login cookies. Changing it logs out everyone. Keep it long and random.                                                                                                                                                                                                                                                           |
| `passwords.user`    | Hashes of the passwords that allow editing. Several at once are fine.                                                                                                                                                                                                                                                                      |
| `passwords.admin`   | Hashes of admin passwords. Admins can also list all pads and delete pads.                                                                                                                                                                                                                                                                  |
| `uploads.mode`      | `off`: no image uploads. `on`: images are kept until their pad is deleted. `expire`: images are deleted after `ttl_days` days.                                                                                                                                                                                                             |
| `uploads.ttl_days`  | Lifetime of images in `expire` mode. Default 30.                                                                                                                                                                                                                                                                                           |
| `uploads.max_bytes` | Largest accepted image. Default 5 MB. PHP's `upload_max_filesize` and nginx's `client_max_body_size` must allow at least this much.                                                                                                                                                                                                        |
| `history.*`         | How long old versions are kept: all of them for `keep_all_days`, then one per day until `daily_days`, one per week until `weekly_days`, then one per month.                                                                                                                                                                                |
| `code_theme`        | Default color scheme for code blocks: `dracula` (default), `github`, `one`, `solarized`, `nord`, `monokai` or `gruvbox`. Each comes in a light and a dark variant, following the system setting. Everyone can pick their own under "Code colors" in a pad's status bar; that choice is stored in their browser and wins over this default. |
| `rate_limits`       | Default `true`. Leave it on; it exists so the automated tests can switch it off.                                                                                                                                                                                                                                                           |

Uploading images always needs a password, even when `access` is `public`. Animated GIFs are not accepted (they would lose their animation), and images too large for PHP's `memory_limit` are refused with a message naming their size.

## Everyday operation

### Passwords

Logins last up to 400 days (the longest browsers keep a cookie). Each login stays tied to the password that was used for it.

- **Add a password:** append its hash (from `app/bin/hash-password`) to the list.
- **Change a password without locking anyone out:** add the new hash and hand out the new password. Remove the old hash once people have switched. Everyone still logged in with the old password is then logged out.
- **Revoke a leaked password at once:** remove its hash. Every login made with it stops working within 15 seconds (the config cache, see above), and connections that are already open stop receiving live updates.
- **Log out everyone:** set `server_secret` to a new random value, for example from `php -r 'echo bin2hex(random_bytes(32)), "\n";'`.

### Pads

- There is no public list of pads. Whoever has a pad's link can open it, as far as `access` allows. Each browser remembers the pads it has opened on the start page.
- **Admins** see an "Admin" menu with "All pads" (a list with a refresh button) and "Delete this pad". Deleting removes the pad with its history and images, and cannot be undone. People who have the pad open see that it was deleted.
- **History:** a version is saved about a minute after someone stops typing. "History" in the toolbar shows the versions; restoring one is itself saved as a version, so it can be undone.
- **Presenting:** "Present" starts a presentation of the pad, with slides separated by a line containing only `---`. The presenter copies the viewer link for the audience. The controls fade out while the mouse rests; `F` switches to fullscreen, and the arrow keys or Space change slides. Viewers follow along and can browse on their own; the "Follow presenter" checkbox brings them back. The presentation ends with "End presentation", or about 30 seconds after the presenter closes the tab.

### What people can write

The built-in **Markdown guide** (`/help`, linked from the start page and from every pad's toolbar) shows every feature with its source, read-only. In short, besides normal Markdown, pads support:

| Feature                  | Syntax                                                                                                                                                                 |
| ------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Tables                   | `\| Name \| Qty \|`, then `\|---\|---:\|`, then rows                                                                                                                   |
| Table of contents        | a line with only `[TOC]` lists and links all headings; headings can also be linked directly as `#h-heading-name`                                                       |
| Checkboxes               | `[ ]` and `[x]` anywhere: in lists (`- [ ] open`), table cells or mid-sentence. People who may edit can click them, which changes the text for everyone.               |
| Code with highlighting   | three backticks plus a language, e.g. ` ```php `. Lines are numbered; ` ```bash=100 ` starts at 100. ` ```bash=0 ` switches the numbers off. A button copies the code. |
| Footnotes                | `text[^1]`, and somewhere `[^1]: the note`                                                                                                                             |
| Highlight, strikethrough | `==marked==`, `~~gone~~`                                                                                                                                               |
| Subscript, superscript   | `H~2~O`, `x^2^`                                                                                                                                                        |
| Emoji                    | `:smile:`, `:tada:`                                                                                                                                                    |
| Boxes                    | `:::info Title` … `:::` (also `success`, `warning`, `danger`)                                                                                                          |
| Definition lists         | a term, then a line starting with `: `                                                                                                                                 |
| Abbreviations            | `*[HTML]: Hyper Text Markup Language`                                                                                                                                  |
| Slides                   | a line with only `---` starts a new slide                                                                                                                              |

### Updating

Pull the new version and run `make deploy` again. Open browser tabs notice the new version and reload by themselves, after any unsaved typing has been saved; the same happens when the config changes. Database changes are applied automatically on the first request after the update. `app_data/` is never touched by a deploy.

### Backups

Back up the whole `app_data/` folder: `config.php`, `phpad.sqlite` and `uploads/`.

The database may be in use while you copy it. Take a consistent snapshot with the `sqlite3` tool:

```bash
sqlite3 app_data/phpad.sqlite ".backup '/path/to/backup/phpad.sqlite'"
```

Or stop PHP-FPM first and copy `phpad.sqlite` together with any `phpad.sqlite-wal` and `phpad.sqlite-shm` files.

**Restoring:** stop PHP-FPM, put the files back into `app_data/`, start PHP-FPM again.

## Troubleshooting

| Symptom                                                                   | Cause and fix                                                                                                                                                                                                                                                                                                                                               |
| ------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| "phPad is not configured correctly"                                       | `config.php` is missing or invalid (a syntax error names its line), or `app_data/` is not writable. The PHP error log names the exact problem.                                                                                                                                                                                                              |
| Edits only appear after a reload; the status bar says "Offline, retrying" | Live updates are not getting through. Check that the vhost includes `snippets/nchan-sub.conf` and that `NCHAN_KEY` is set in the FPM pool. The error log shows `nchan publish ... failed, HTTP 403` for a wrong key and `HTTP 0` when nginx's publish port is unreachable.                                                                                  |
| Pasting an image does nothing except a message                            | The message says why: uploads are switched off (`uploads.mode` is `off`, which `init-config` writes by default), the person is not logged in, or the pad is read-only for them.                                                                                                                                                                             |
| Image upload fails with "larger than" or HTTP 413                         | Raise `uploads.max_bytes`, PHP's `upload_max_filesize`/`post_max_size` and nginx's `client_max_body_size` together.                                                                                                                                                                                                                                         |
| Status bar shows "Saving…" for a while; HTTP 503 "The server is busy"     | Many people are writing at once and the database was locked longer than 5 s. Nothing is lost: browsers keep the edits and retry. In a load test on shared hosting, 80 people typing continuously in one pad got their keystrokes to everyone within 0.3 s (p95), and 150 people spread over 15 pads ran without a single error; normal teams type far less. |
| "Too many requests"                                                       | A rate limit was hit: 10 login attempts per 15 minutes per IP, plus limits on new pads, uploads and anonymous edits. Wait a few minutes.                                                                                                                                                                                                                    |
| Everyone was logged out                                                   | `server_secret` changed, or the password they logged in with was removed from `config.php`.                                                                                                                                                                                                                                                                 |
| The editor does not load after an update                                  | Reload the page. Tabs that were open during a deploy reload by themselves the first time they need new code.                                                                                                                                                                                                                                                |

Nothing is lost when nginx or nchan restart: every edit is saved in the database first, and browsers catch up when they reconnect.

## License

MIT, see `LICENSE`.
