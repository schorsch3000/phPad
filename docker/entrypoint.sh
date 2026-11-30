#!/usr/bin/env bash
# Starts phPad in the container: config, database, then php-fpm and nginx. If either of them stops,
# the container stops (and the restart policy brings it back).
set -euo pipefail

APP=/srv/phpad/app
DATA="$PHPAD_DATA_DIR" # /data, set in the Dockerfile

mkdir -p "$DATA"
php "$APP/bin/init-config" "$DATA" # creates the commented config.php on the first start, else does nothing
php /usr/local/lib/phpad/apply-env.php "$DATA/overrides.json"
chown -R www-data:www-data "$DATA"
chmod 0750 "$DATA"
chmod 0600 "$DATA"/config.* "$DATA/overrides.json"
php "$APP/bin/check-config" "$DATA" || [ $? -eq 2 ] # 2 = only warnings, they are printed
su -s /bin/sh www-data -c "php '$APP/bin/migrate' '$DATA'" > /dev/null

# nginx and php-fpm talk to each other only inside this container: a fresh publish key per start
NCHAN_KEY="$(head -c 32 /dev/urandom | base64 | tr -d '/+=')"
export NCHAN_KEY
printf '"%s" "phpad";\n' "$NCHAN_KEY" > /etc/nginx/nchan-keys.conf

# tuning from the environment, passed on to PHP-FPM (docker/php-fpm.conf); empty means the default
export PHPAD_WRITE_BUFFER_SECONDS="${PHPAD_WRITE_BUFFER_SECONDS:-}" PHPAD_CONFIG_CACHE_SECONDS="${PHPAD_CONFIG_CACHE_SECONDS:-}"

# housekeeping (expired images, old presentations, history thinning) every 15 minutes
(while sleep 900; do su -s /bin/sh www-data -c "php '$APP/bin/cleanup' '$DATA'" || true; done) &

# On stop (docker stop/compose down: SIGTERM), edits may still wait in PHP-FPM's memory (the write
# buffer, about 2 s). First nginx stops, so no new edits arrive (a fast stop: a graceful one would
# wait for the open live connections, which never end by themselves). Then a request with
# X-Phpad-Flush goes straight to PHP-FPM and writes them back; twice, because requests that were
# already inside PHP may still add some. Then PHP-FPM stops. tini passes the signal only to this script.
stop() {
    kill -TERM "$web" 2> /dev/null && wait "$web"
    for _ in 1 2; do
        php /usr/local/lib/phpad/fcgi-flush.php /run/php/phpad.sock /srv/phpad/htdocs/index.php "$DATA" || true
        sleep 0.5
    done
    kill -QUIT "$fpm" 2> /dev/null && wait "$fpm"
    exit 0
}
trap stop TERM INT

rm -f /run/nchan/pub.sock # left over if the container was stopped hard; nginx creates it anew
php-fpm8.4 --nodaemonize &
fpm=$!
nginx -g 'daemon off;' &
web=$!
wait -n
exit $?
