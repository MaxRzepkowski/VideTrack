#!/bin/sh
# Writes the API's OpenAPI document, or with --check compares it with the code.
# Run inside the app container: docker compose run --rm app composer api-spec
#
# What an instance serves depends on its settings (a media type without its
# keys is not offered), so the document is written from settings of its own:
# every type on, an empty database, no version.

spec=docs/api/openapi.json

write() {
    IGDB_CLIENT_ID=spec IGDB_CLIENT_SECRET=spec HARDCOVER_API_KEY=spec MAL_CLIENT_ID=spec COMICVINE_API_KEY=spec \
        APP_VERSION=dev APP_LOCALE=en DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array \
        php artisan scramble:export --path="$1"
}

if [ "$1" != --check ]; then
    write "$spec"
    exit
fi

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT

# The generator reports what it could not work out as warnings; they stop nothing.
write "$dir/openapi.json" >"$dir/log" 2>&1 || { cat "$dir/log"; exit 1; }

if ! diff -u "$spec" "$dir/openapi.json"; then
    echo "$spec is out of date: run composer api-spec"
    exit 1
fi
