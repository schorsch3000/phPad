# Installation

This page installs phPad on a web server with nginx (with the nchan module) and PHP-FPM. For the container instead, see [Docker](docker.md).

## What you need

- **nginx with the nchan module** (Debian/Ubuntu: `libnginx-mod-nchan`). nchan's publish server must be set up as in `dev/nginx/nchan.conf`, with a publish key for your domain, and the vhost must include `dev/nginx/nchan-sub.conf` (installed as `snippets/nchan-sub.conf`).
- **PHP 8.4 with PHP-FPM** and the extensions `pdo_sqlite`, `gd` (with PNG, JPEG, GIF and WebP support) and `mbstring`.
- **Recommended: APCu** (`php8.4-apcu`). With it, phPad caches its config, batches database writes and keeps rate-limit counters in memory. Without it everything still works, with noticeably more database work, which matters with more than a handful of people. **But only if nobody else can run PHP code under the same PHP-FPM master process:** see [APCu and other users](#apcu-and-other-users).
- **SSH access with rsync**, for deploying from a checkout of this repository.
- **On the machine you deploy from:** `make`, Node.js 22+ and npm. The deploy builds the JavaScript and CSS there; the built files are not part of the repository.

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

**`app_data/` holds everything that matters: back it up (see [Backups](operations.md#backups)).** It must not be inside the webroot.

## 1. Copy the files

**From a release:** every release on GitHub (from 0.3.0 on) has `phPad-<version>.tar.gz` (and its `.sha256`): `app/` and `htdocs/` with the built frontend, exactly what a deploy copies, so no Node.js is needed. Unpack it and put both folders next to `app_data/`:

```bash
sha256sum -c phPad-0.6.1.tar.gz.sha256
tar xzf phPad-0.6.1.tar.gz
rsync -a --delete phPad-0.6.1/app/ /home/user/domains/pad.example.com/app/
rsync -a --delete phPad-0.6.1/htdocs/ /home/user/domains/pad.example.com/htdocs/
```

Updates work the same way: `app/` first, then `htdocs/`; `app_data/` is never part of the archive.

**From a checkout** of this repository, on your own machine:

```bash
cat > dev/deploy.env <<'EOF'
DEPLOY_HOST=user@server.example.com
DEPLOY_DIR=/home/user/domains/pad.example.com
EOF
make deploy
```

This builds the frontend (installing the npm packages on first use) and copies `htdocs/` and `app/` into `DEPLOY_DIR`. Instead of `dev/deploy.env` you can also set `DEPLOY_HOST` and `DEPLOY_DIR` as environment variables, for example in a direnv `.envrc`. A relative `DEPLOY_DIR` is taken from the remote user's home folder. Without the script, run `make build` first and then copy the two folders any other way.

## 2. nchan

nchan delivers the live updates. Its configuration lives at the http level of nginx and is shared by all sites on the server; the files in `dev/nginx/` are the ones phPad is tested with:

```bash
sudo cp dev/nginx/nchan.conf /etc/nginx/conf.d/nchan.conf          # publish server on 127.0.0.1:8090
sudo cp dev/nginx/nchan-sub.conf /etc/nginx/snippets/nchan-sub.conf  # included by the vhost below
key=$(head -c 32 /dev/urandom | base64 | tr -d '/+=')
echo "\"$key\" \"pad.example.com\";" | sudo tee -a /etc/nginx/nchan-keys.conf
echo "$key"                                                          # NCHAN_KEY for the PHP-FPM pool
```

`nchan-keys.conf` maps each publish key to a domain, and channels are scoped by it: the domain must be the first `server_name` of the vhost. Keep the file readable only for root and nginx.

## 3. nginx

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
        fastcgi_param HTTP_HOST $host;      # HTTP/3 sends no Host header, only :authority
        fastcgi_pass unix:/run/php/php8.4-fpm-pad.sock;
    }

    include snippets/nchan-sub.conf;
}
```

The `/assets/` block is optional, but without it browsers re-check the JavaScript on every visit.

To serve several sites from one installation, list all their host names in `server_name` and see [Several sites on one installation](configuration.md#several-sites-on-one-installation).

## 4. PHP-FPM pool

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

`NCHAN_KEY` is a secret. Never put it in `config.php` or anywhere in the webroot. Further variables for the pool are listed in [Configuration](configuration.md#environment-variables).

**Publishing over a Unix socket (optional).** phPad publishes every edit and cursor move to nchan with an HTTP request to `127.0.0.1:8090`, over a connection each PHP-FPM worker keeps open. A Unix socket is a little cheaper still and needs no port. If you run nginx yourself, you can let it serve the publish location on a Unix socket as well and set `NCHAN_PUB_SOCKET`: copy the `server` block of `docker/nchan-pub-socket.conf` into the http level of your nginx config. The Docker image does this already.

## 5. Create the configuration

On the server:

```bash
cd /home/user/domains/pad.example.com
php app/bin/init-config            # creates app_data/config.php: every option, explained
php app/bin/hash-password          # asks for a password, prints its hash
```

Run `hash-password` once for each password you want, and paste the hashes into `app_data/config.php` (the comments in the file say where). `init-config --admin-password=…` does this in one step. All settings are described in [Configuration](configuration.md).

Make sure the PHP-FPM user can write to `app_data/`. phPad creates the database and the `uploads/` folder there.

## 6. Cron jobs

```cron
*/15 * * * * php /home/user/domains/pad.example.com/app/bin/cleanup
* * * * * curl -fsS -o /dev/null https://pad.example.com/api/me
```

- `cleanup` deletes expired images and old presentations, thins out old history versions, and deletes empty pads if `delete_empty_pads_after_days` is set. phPad also does this on about 1 % of requests, so the job is a safety net for quiet servers.
- The `curl` line matters with APCu: phPad then keeps new edits in memory for about 2 seconds and writes them to the database together. Any request writes back what is still waiting, and this one makes sure it happens even when nobody else is around. See [Storage](storage.md#write-buffer).

## 7. Check

Open the site, log in with a password, create a pad, and open it in a second browser (or a private window). Typing in one window should show up in the other immediately. If not, see [Troubleshooting](operations.md#troubleshooting).

## APCu and other users

APCu's memory belongs to the PHP-FPM **master** process and is shared by all its pools: separate pools, sockets and Linux users do not separate it. Any PHP code running under the same master can read and change every entry. phPad keeps in APCu:

- the whole config, including `server_secret` and the password hashes (for 15 seconds at a time),
- new edits of every pad (for about 2 seconds, the write buffer),
- the rate-limit counters.

Whoever can read the config can forge an admin login (with `server_secret`), and whoever can write it can change who may do what; with the write buffer, edits can be read or injected.

This does not matter when only you can run PHP code under that master: the Docker image (its own PHP-FPM), your own server, or a host that gives each customer their own PHP-FPM master. It does matter on shared hosting where one PHP-FPM master serves several customers (one master per PHP version, with a pool per customer, is a common setup): there, do not enable APCu for phPad, or switch off what it keeps there:

```ini
env[PHPAD_CONFIG_CACHE_SECONDS] = 0   ; read config.php on every request
env[PHPAD_WRITE_BUFFER_SECONDS] = 0   ; write every edit at once
```

The rate-limit counters stay in APCu as long as it is enabled; someone else could only raise or reset phPad's limits with them.
