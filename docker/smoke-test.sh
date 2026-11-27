#!/usr/bin/env bash
# Smoke test for a running phPad container: login, create a pad, store an edit and receive it live.
#   docker/smoke-test.sh http://localhost:8080 <admin password>
set -euo pipefail
BASE="${1:-http://localhost:8080}"
PASSWORD="${2:?admin password}"
JAR="$(mktemp)"
EVENTS="$(mktemp)"
trap 'rm -f "$JAR" "$EVENTS"' EXIT

for _ in $(seq 60); do curl -fs -o /dev/null "$BASE/api/me" && break; sleep 1; done
role=$(curl -fs -c "$JAR" -H 'Content-Type: application/json' -X POST "$BASE/api/login" -d "{\"password\":\"$PASSWORD\"}" | php -r 'echo json_decode(stream_get_contents(STDIN))->role;')
[ "$role" = admin ] || { echo "login failed (role: $role)"; exit 1; }
csrf=$(curl -fs -b "$JAR" "$BASE/api/me" | php -r 'echo json_decode(stream_get_contents(STDIN))->csrf;')
pad=$(curl -fs -b "$JAR" -H "X-CSRF-Token: $csrf" -X POST "$BASE/api/pads" | php -r 'echo json_decode(stream_get_contents(STDIN))->id;')

# listen live, then store an edit: it has to arrive through nginx/nchan
curl -sN -b "$JAR" -H 'Accept: text/event-stream' --max-time 5 "$BASE/events/pad/$pad" > "$EVENTS" || true &
sleep 1
curl -fs -b "$JAR" -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' \
    -X POST "$BASE/api/pads/$pad/updates" -d '{"steps":[{"t":0,"u":"AAA="}]}' > /dev/null
wait
grep -q '"type":"update"' "$EVENTS" || { echo "the edit did not arrive live"; cat "$EVENTS"; exit 1; }
curl -fs "$BASE/" | grep -q 'assets/app-' || { echo "the page shell is missing the built frontend"; exit 1; }
echo "smoke test passed: login, pad, edit stored and delivered live"
