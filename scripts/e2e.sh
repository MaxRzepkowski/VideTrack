#!/usr/bin/env bash
# scripts/e2e.sh <built app image> <Playwright image> [chromium|firefox|webkit]
# Set PLAYWRIGHT_CORE to an installed playwright-core matching the browser image.
set -euo pipefail
cd "$(dirname "$0")/.."
image=${1:?Supply the built app image}
browser=${2:?Supply a Playwright image with Node 24}
engine=${3:-chromium}
case "$engine" in chromium|firefox|webkit) ;; *) exit 2 ;; esac
export E2E_SUITE=${E2E_SUITE:-all}
case "$E2E_SUITE" in all|library|recovery|visual|pwa) ;; *) echo 'Unknown E2E_SUITE' >&2; exit 2 ;; esac
driver=${PLAYWRIGHT_CORE:-$PWD/node_modules/playwright-core}
[[ -f "$driver/package.json" ]] || { echo 'Missing PLAYWRIGHT_CORE. Browser tests did not run.' >&2; exit 2; }
work=$(mktemp -d)
name="journeys-${work##*.}"
output="$PWD/storage/snapshots/$name/$engine"
mkdir -p "$output"
echo "Report: $output"
cleanup() {
    set +e
    if [[ -s "$work/server" ]]; then
        docker logs "$(cat "$work/server")" >"$output/server.log" 2>&1
    fi
    for instance in browser server seed; do
        if [[ -s "$work/$instance" ]]; then
            docker rm -fv "$(cat "$work/$instance")" >/dev/null 2>&1
        fi
    done
    if [[ -n ${volume:-} ]]; then docker volume rm "$volume" >/dev/null; fi
    if [[ -n ${versions:-} ]]; then docker volume rm "$versions" >/dev/null; fi
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
volume=$(docker volume create)
versions=$(docker volume create)
port=$((20000 + RANDOM))
origin="http://127.0.0.1:$port"
export APP_KEY="base64:$(openssl rand -base64 32)"
envs=(-e APP_KEY -e APP_URL="$origin" -e APP_TIMEZONE=UTC -e DEFAULT_LOCALE=en
    -e TMDB_API_KEY=testing -e IGDB_CLIENT_ID=testing -e IGDB_CLIENT_SECRET=testing
    -e HARDCOVER_API_KEY=testing -e DB_CONNECTION=sqlite -e DB_DATABASE=/data/library.sqlite
    -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=database)
# Only code and test fixtures enter the seeder. The host database and environment stay outside.
sources=()
for path in app bootstrap/app.php bootstrap/providers.php config database/factories database/migrations lang resources routes tests artisan composer.json package.json vite.config.ts tsconfig.json public/offline.html public/logo.svg vendor node_modules; do
    sources+=(-v "$PWD/$path:/app/$path:ro")
done
docker run --pull=never --cidfile "$work/seed" --network none "${envs[@]}" "${sources[@]}" -w /app \
    -v "$volume:/data" -v "$versions:/versions" -e APP_ENV=testing -e BCRYPT_ROUNDS=4 \
    -e E2E_SUITE "${DEV_IMAGE:-videtrack-dev}" sh tests/Browser/prepare.sh
# Loopback belongs to this run alone, including the fixture server in the browser process.
sed -E "s#https://(api.themoviedb.org|query.wikidata.org|api.igdb.com|id.twitch.tv|api.tvmaze.com|api.hardcover.app|api.simkl.com)#http://127.0.0.1:9091/\\1#g" config/tracker.php >"$work/tracker.php"
server=$(docker run -d --pull=never --cidfile "$work/server" --network none "${envs[@]}" -e RUN_UID="$(id -u)" -e SERVER_NAME=":$port" \
    -v "$volume:/data" -v "$versions:/versions" -v "$work/tracker.php:/app/config/tracker.php:ro" \
    -v "$PWD/tests/Browser:/journeys:ro" "$image" sh /journeys/serve.sh)
for attempt in {1..60}; do
    if docker exec "$server" curl -fs "$origin/up" >/dev/null; then break; fi
    if [[ $attempt = 60 || $(docker inspect -f '{{.State.Running}}' "$server") != true ]]; then
        docker logs "$server" | tail -15
        exit 1
    fi
    sleep 1
done
refs=()
if [[ -n ${E2E_REFERENCE:-} ]]; then
    [[ -d "$E2E_REFERENCE/$engine" ]] || { echo "Missing reference for $engine" >&2; exit 1; }
    refs+=(-v "$E2E_REFERENCE/$engine:/reference:ro")
fi
docker run --pull=never --cidfile "$work/browser" --network "container:$server" --shm-size=1g --user "$(id -u):$(id -g)" -e HOME=/tmp \
    -v "$driver:/driver:ro" -v "$PWD/tests:/tests:ro" -v "$PWD/node_modules/axe-core:/axe:ro" \
    --group-add 33 -v "$volume:/data:ro" -v "$versions:/versions" -v "$output:/report" "${refs[@]}" \
    -e E2E_SUITE -e APP_URL="$origin" -e ENGINE="$engine" --entrypoint node "$browser" /tests/Browser/run.mjs
docker exec "$server" test ! -f /tmp/unexpected-request
