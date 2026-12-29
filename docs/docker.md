# Docker

phPad runs as a single container: nginx with nchan, PHP-FPM with APCu, and SQLite. Images for amd64 and arm64 (for example a Raspberry Pi) are published as `ghcr.io/schorsch3000/phpad`.

## Running it

```bash
mkdir phpad && cd phpad
curl -O https://raw.githubusercontent.com/schorsch3000/phpad/main/docker-compose.yml
echo 'PHPAD_ADMIN_PASSWORD=choose-a-long-password' > .env
docker compose up -d
```

Then open http://localhost:8080 and log in with that password. To build the image yourself from a checkout, use `docker compose up -d --build`.

- **Settings** from the environment (in `docker-compose.yml` or `.env`) are applied at every start:
    - `PHPAD_ADMIN_PASSWORD` (required), `PHPAD_USER_PASSWORD` (optional): valid in addition to the hashes in `config.php`; they are kept in `data/overrides.json`, which the container rewrites at every start
    - `PHPAD_ACCESS` (`public`, `public-read`, `private`), `PHPAD_PAD_LIST` and `PHPAD_PAD_SEARCH` (`admins`, `logged-in`, `everyone`), `PHPAD_TAGS` (`off`, `admins`, `editors`), `PHPAD_UPLOADS` (`off`, `on`, `expire`), `PHPAD_CODE_THEME`, `PHPAD_SEND_DELAY_MS`, `PHPAD_DELETE_EMPTY_PADS_AFTER_DAYS` (`0` off, or `7` and more)
    - `PHPAD_WRITE_BUFFER_SECONDS`, `PHPAD_CONFIG_CACHE_SECONDS`: tuning
    - all explained in [Configuration](configuration.md)
- **Everything else** is in `data/config.php` next to `docker-compose.yml` (mounted as `/data`, together with the database and the images); every option is explained in the file itself and in [Configuration](configuration.md). Check it with `docker compose exec phpad php app/bin/check-config`. The container makes the folder belong to the web server user (uid 33).
- **HTTPS:** put a reverse proxy in front (Caddy, Traefik, nginx) that sends `X-Forwarded-Proto` and `X-Forwarded-For`. Live updates are Server-Sent Events: the proxy must not buffer responses (Caddy and Traefik don't; for nginx as proxy, the container marks the live connection with `X-Accel-Buffering: no`).
- **Updates:** `docker compose pull && docker compose up -d`. Open browser tabs reload by themselves. Before it stops, the container writes back edits still waiting in memory, so updating and restarting lose nothing.
- **Backups:** copy the `data` folder, ideally with the container stopped for a consistent database copy: `docker compose stop && tar czf phpad-data.tgz data && docker compose start`.
- **Logs** go to stdout (`docker compose logs`). Update and cursor requests and live connections are not logged, only page loads, API calls and errors.
- **Several sites** in one container: see [Several sites on one installation](configuration.md#several-sites-on-one-installation). The tenant folders go into `data/`; the `PHPAD_*` settings variables do not apply then.
- **Housekeeping** runs inside the container every 15 minutes. The health check (`/api/me` every 30 s) also writes back edits still waiting in memory, so no cron job is needed.

## Inside the image

- `Dockerfile`: a Node stage builds the frontend; the runtime image is Debian trixie with nginx + libnginx-mod-nchan, PHP-FPM 8.4 with APCu and tini, with `htdocs/` and `app/` under `/srv/phpad` and the data folder at `/data` (`PHPAD_DATA_DIR`, a volume; `docker-compose.yml` bind-mounts `./data`).
- `docker/entrypoint.sh`: on SIGTERM (tini forwards it to the entrypoint only) it stops nginx first, so no new edits arrive (fast: a graceful nginx stop would wait for the live connections, which never end by themselves). Then `docker/fcgi-flush.php` sends a request with `X-Phpad-Flush` straight to PHP-FPM over FastCGI, twice, which writes back the write buffer; then PHP-FPM stops. PHP-FPM's own graceful stop does not wait for a worker that has answered and is waiting to flush, so the explicit flush is needed. At start it creates the commented `config.php` (first start only), writes `overrides.json` from `PHPAD_*` environment variables on every start (`docker/apply-env.php`; the hash of an unchanged password is kept so logins stay valid), runs migrations, generates a fresh `NCHAN_KEY` per start (nginx and PHP only talk inside the container), runs housekeeping every 15 minutes, then php-fpm and nginx. If either exits, the container exits.
- nginx uses the production nchan configs from `dev/nginx/` unchanged, plus `docker/site.conf` (real client IP from private-network proxies, `X-Accel-Buffering: no` on the SSE responses only, no access log lines for live traffic) and `docker/nchan-pub-socket.conf`.
- PHP publishes over a Unix socket (`NCHAN_PUB_SOCKET=/run/nchan/pub.sock`; `docker/nchan-pub-socket.conf` serves the publish location there once more), and each PHP-FPM worker keeps its connection open (see [Live sync](sync.md#nchan)). No TCP connection means no entry in the kernel's connection-tracking table, which Docker's firewall rules use: on a Raspberry Pi it holds 7680 entries, each kept 120 s after the connection closes, and a connection per publish fills it at about 20 people typing, after which publishes are dropped. The entrypoint removes a socket file left over from a hard stop, otherwise nginx cannot bind.
- `docker/opcache.ini`: no file timestamp checks (the code never changes in a running container), and `opcache.preload` (`docker/preload.php`) loads all classes when PHP-FPM starts, instead of autoloading a dozen class files per request.
- The login cookie is `Secure` only when the request came over HTTPS (directly or `X-Forwarded-Proto: https`), so the container also works over plain HTTP on a LAN.
- `.github/workflows/docker.yml` builds the image, runs `docker/smoke-test.sh` against it (login, pad, edit stored and delivered live), and pushes `ghcr.io/<owner>/phpad` (amd64 + arm64) from main and version tags.
