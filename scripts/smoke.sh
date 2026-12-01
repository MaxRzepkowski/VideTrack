#!/usr/bin/env bash
# Does a built image start the way the install guide promises, and does an
# upgrade keep a real instance working? Runs on the host (needs docker and
# curl), not in the dev container.
#
#   scripts/smoke.sh <image>               fresh start: healthy, /up, sign-in
#   scripts/smoke.sh <image> <previous>    the same, on a volume <previous>
#                                          set up first: what an upgrade meets
#
# Only a fake TMDB key: nothing here needs the network beyond the container.
set -euo pipefail

image=$1
previous=${2:-}
name=videtrack-smoke-$$
volume=videtrack-smoke-data-$$
port=${SMOKE_PORT:-18080}
base="http://127.0.0.1:$port"
email=admin@example.com
password=smoke-test-password
jar=$(mktemp)

cleanup() {
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker volume rm "$volume" >/dev/null 2>&1 || true
    rm -f "$jar"
}
trap cleanup EXIT

start() {
    docker run -d --name "$name" -p "127.0.0.1:$port:80" -v "$volume:/data" \
        -e TMDB_API_KEY=smoke-test-key -e APP_URL="$base" \
        -e ADMIN_EMAIL="$email" -e ADMIN_PASSWORD="$password" \
        "$1" >/dev/null
}

wait_healthy() {
    tries=0
    until [ "$(docker inspect -f '{{.State.Health.Status}}' "$name")" = healthy ]; do
        tries=$((tries + 1))
        if [ "$tries" -gt 60 ] || [ "$(docker inspect -f '{{.State.Running}}' "$name")" != true ]; then
            echo "smoke: $1 never became healthy" >&2
            docker logs "$name" >&2
            exit 1
        fi
        sleep 3
    done
}

# Signs in through the form, as a browser does: the CSRF token comes from the
# XSRF-TOKEN cookie of the login page. The address goes under both field
# names: the release an upgrade starts from may still read `email`.
sign_in() {
    rm -f "$jar"
    curl -fsS -c "$jar" -b "$jar" -o /dev/null "$base/login"
    raw=$(awk '$6 == "XSRF-TOKEN" { print $7 }' "$jar")
    token=$(printf '%b' "$(printf '%s' "$raw" | sed 's/%/\\x/g')")
    status=$(curl -sS -c "$jar" -b "$jar" -o /dev/null -w '%{http_code}' \
        -H "X-XSRF-TOKEN: $token" -H 'Accept: text/html' \
        --data-urlencode "login=$email" --data-urlencode "email=$email" \
        --data-urlencode "password=$password" "$base/login")
    location=$(curl -sS -c "$jar" -b "$jar" -o /dev/null -w '%{http_code}' "$base/dashboard")

    if [ "$status" != 302 ] || [ "$location" != 200 ]; then
        echo "smoke: signing in failed (login $status, dashboard $location)" >&2
        docker logs "$name" >&2
        exit 1
    fi
}

check() {
    wait_healthy "$1"
    curl -fsS -o /dev/null "$base/up"
    curl -fsS -o /dev/null "$base/login"
    sign_in
    echo "smoke: $1 starts, answers and signs in"
}

key() {
    docker exec "$name" cat /data/app.key
}

sql() {
    docker exec -u www-data "$name" sqlite3 /data/database.sqlite "$1"
}

snapshots() {
    docker exec "$name" sh -c "find /data/backups -name 'pre-migrate-*.sqlite' 2>/dev/null | wc -l"
}

ran=0
if [ -n "$previous" ]; then
    start "$previous"
    check "$previous"
    kept=$(key)
    ran=$(sql 'SELECT count(*) FROM migrations')
    docker rm -f "$name" >/dev/null
fi

start "$image"
check "$image"

# A snapshot only before migrations that run: one for an upgrade that brings
# some, none for a fresh database or a restart.
expected=0
if [ "$ran" -gt 0 ] && [ "$(sql 'SELECT count(*) FROM migrations')" -gt "$ran" ]; then
    expected=1
fi
if [ "$(snapshots)" != "$expected" ]; then
    echo "smoke: expected $expected backup(s) before migrating, found $(snapshots)" >&2
    exit 1
fi
docker restart "$name" >/dev/null
check "$image after a restart"
if [ "$(snapshots)" != "$expected" ]; then
    echo "smoke: a restart with nothing to migrate took a backup" >&2
    exit 1
fi

# The service worker is written to the web root, beside the build rather than in it,
# so the image has to copy it on its own.
curl -fsS -o /dev/null "$base/sw.js"
curl -fsS -o /dev/null "$base/manifest.webmanifest"

# Caddy's admin API would stop the web server for any request from inside
# the container; the image switches it off.
if docker exec "$name" curl -s -o /dev/null localhost:2019/config/; then
    echo "smoke: Caddy's admin API answers on localhost:2019" >&2
    exit 1
fi

# The first start makes the web push keys next to the database.
if ! docker exec "$name" test -s /data/vapid.json; then
    echo "smoke: the first start made no web push keys" >&2
    exit 1
fi

# Stored tokens are encrypted with it: a new key would lock them all away.
if [ -n "$previous" ] && [ "$(key)" != "$kept" ]; then
    echo "smoke: the app key changed across the upgrade" >&2
    exit 1
fi

# A restore after a hard stop: the change made after the backup stays in the
# write-ahead log the kill leaves behind, and must not come back with it.
sql ".backup '/data/backups/smoke.sqlite'"
sql 'UPDATE users SET password = NULL'
docker kill "$name" >/dev/null
docker run --rm -v "$volume:/data" "$image" php artisan vide:backup:restore smoke.sqlite
docker start "$name" >/dev/null
check "$image after a restore"

# A nightly backup is compressed: the restore unpacks it on the way.
sql ".backup '/data/backups/smoke-compressed.sqlite'"
docker exec -u www-data "$name" gzip /data/backups/smoke-compressed.sqlite
sql 'UPDATE users SET password = NULL'
docker stop "$name" >/dev/null
docker run --rm -v "$volume:/data" "$image" php artisan vide:backup:restore smoke-compressed.sqlite.gz
docker start "$name" >/dev/null
check "$image after a restore of a compressed backup"

# A database a newer image migrated stops the start, and the log says why.
sql "INSERT INTO migrations (migration, batch) VALUES ('2999_01_01_000000_from_a_newer_build', 999)"
docker restart "$name" >/dev/null
# The whole log first: `grep -q` stops reading at a match, and under pipefail
# the `docker logs` it cut off would fail the check on a long log.
if [ "$(docker wait "$name")" != 1 ] || [[ "$(docker logs "$name" 2>&1)" != *'newer VideTrack'* ]]; then
    echo "smoke: $image started on a database a newer image migrated" >&2
    docker logs "$name" >&2
    exit 1
fi
echo "smoke: $image refuses a database a newer image migrated"
