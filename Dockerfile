# phPad in one container: nginx with nchan, PHP-FPM, SQLite. /data (config, database, images) is the volume.
# See docker-compose.yml and docs/docker.md.

# --- frontend build (Node is not needed at runtime) ---------------------------------------------
FROM node:22-bookworm-slim AS frontend
WORKDIR /src
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY frontend frontend
RUN npm run build

# --- runtime ------------------------------------------------------------------------------------
FROM debian:trixie-slim

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      nginx libnginx-mod-nchan \
      php8.4-fpm php8.4-cli php8.4-opcache php8.4-sqlite3 php8.4-gd php8.4-curl php8.4-mbstring php8.4-apcu \
      tini curl ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && rm -f /etc/nginx/sites-enabled/default /etc/php/8.4/fpm/pool.d/www.conf \
 && mkdir -p /run/php /var/lib/nginx/body /run/nchan \
 && chown root:www-data /run/nchan && chmod 0750 /run/nchan \
 && ln -sf /dev/stdout /var/log/nginx/access.log \
 && ln -sf /dev/stderr /var/log/nginx/error.log

# the nchan configs are the same as on the production host (dev/nginx), the site is Docker-specific
COPY dev/nginx/nchan.conf /etc/nginx/conf.d/nchan.conf
COPY dev/nginx/nchan-sub.conf /etc/nginx/snippets/nchan-sub.conf
COPY docker/nchan-pub-socket.conf /etc/nginx/conf.d/nchan-pub-socket.conf
COPY docker/site.conf /etc/nginx/sites-enabled/phpad.conf
COPY docker/php-fpm.conf /etc/php/8.4/fpm/php-fpm.conf
COPY docker/opcache.ini /etc/php/8.4/fpm/conf.d/99-phpad-opcache.ini
COPY docker/apply-env.php /usr/local/lib/phpad/apply-env.php
COPY docker/fcgi-flush.php /usr/local/lib/phpad/fcgi-flush.php
COPY docker/preload.php /usr/local/lib/phpad/preload.php
COPY docker/entrypoint.sh /usr/local/bin/phpad-entrypoint

WORKDIR /srv/phpad
# the data folder lives outside the app: phPad and its CLI scripts find it through PHPAD_DATA_DIR
ENV PHPAD_DATA_DIR=/data
# PHP publishes to nchan over this socket (docker/nchan-pub-socket.conf)
ENV NCHAN_PUB_SOCKET=/run/nchan/pub.sock
COPY app app
COPY htdocs/index.php htdocs/index.php
COPY --from=frontend /src/htdocs/assets htdocs/assets

VOLUME /data
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s CMD curl -fsS -o /dev/null http://127.0.0.1/api/me || exit 1

# tini forwards stop signals to the entrypoint only: it writes back buffered edits, then stops php-fpm and nginx in order
ENTRYPOINT ["tini", "--", "/usr/local/bin/phpad-entrypoint"]
