# Base images pinned by digest, so a rebuild starts from the base that was
# tested; bump the tag and the digest together.
FROM dunglas/frankenphp:1-php8.5@sha256:5d79780df5aabf790f6812481b2515a209a5a9a16d6a9515b7e727f3a1dc30f7 AS base

COPY --from=mlocati/php-extension-installer@sha256:4fd45396c16685266d32bf147a24ecd5e81029d3820295895bf4a90131190ac9 /usr/bin/install-php-extensions /usr/local/bin/

RUN install-php-extensions pdo_sqlite intl zip gd exif pcntl bcmath opcache

# Data imports (settings) accept files up to 50 MB; PHP's 2M/8M defaults
# would reject them before Laravel ever sees the request. The memory ceiling
# is raised for the same class of reason: a show like Tagesschau carries 21k
# episode rows, and its details page has no room to work under the 128M
# default.
RUN printf 'upload_max_filesize=64M\npost_max_size=64M\nmemory_limit=256M\n' \
    > /usr/local/etc/php/conf.d/uploads.ini

# The vendor tree and the built front are the same on every platform, so
# both stages run natively on the build machine instead of under emulation.
FROM --platform=$BUILDPLATFORM base AS vendor

COPY --from=composer:2@sha256:ca11f643d7791ebdd90a34fc20caf11380d434007ae539a9ea75cd9212e13dca /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-interaction
COPY . .
# storage stays out of the build context; package discovery boots the app,
# which wants its skeleton. The front's sources stay in the stage that
# compiles them.
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --optimize \
    && rm -rf resources/js resources/css package.json package-lock.json vite.config.ts tsconfig.json

FROM --platform=$BUILDPLATFORM node:26-alpine@sha256:6bd9ab43c0ec0190ca7b2d193906cb8b7edf6e7f4afa43ddeccd6452710bffb5 AS frontend

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# The base image keeps PHP's compilers and headers so extensions can be built
# on it; the running app needs only the binaries, the extensions and the
# libraries they load. Those are gathered here, and the Debian packages that
# own the libraries are listed by name (the way the official PHP image keeps
# its own runtime dependencies), so the final image installs them through apt
# and a scanner reading the package database sees every one of them.
FROM base AS runtime

RUN set -eu; \
    mkdir -p /runtime/usr/local/bin /runtime/usr/local/lib/php /runtime/usr/local/etc /runtime/etc; \
    # cp -a keeps the capability FrankenPHP's image gives the binary, which
    # lets it bind port 80 as www-data.
    cp -a /usr/local/bin/frankenphp /usr/local/bin/php /runtime/usr/local/bin/; \
    cp -a /usr/local/lib/*.so* /runtime/usr/local/lib/; \
    cp -a /usr/local/lib/php/extensions /runtime/usr/local/lib/php/; \
    cp -a /usr/local/etc/php /runtime/usr/local/etc/; \
    cp -a /etc/caddy /runtime/etc/; \
    find /runtime -type f \( -perm -u+x -o -name '*.so*' \) -exec ldd {} + > /tmp/ldd; \
    if grep 'not found' /tmp/ldd >&2; then exit 1; fi; \
    awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) next; gsub("^/(usr/)?", "", so); print "*" so }' /tmp/ldd \
        | sort -u > /tmp/libraries; \
    # Each step on its own, so a library no package owns stops the build
    # by name instead of dropping out of the list.
    dpkg-query --search $(cat /tmp/libraries) > /tmp/owners; \
    grep -v '^diversion ' /tmp/owners | cut -d: -f1 | tr -s ', ' '\n' | sort -u > /runtime-packages; \
    test -s /runtime-packages

# The same Debian release as FrankenPHP's image: the library packages listed
# above carry that release's names, so a mismatch stops the build at apt.
FROM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0 AS app

# supervisor runs the three processes, sqlite3 takes the operator's online
# backups, curl answers the health check, media-types gives Caddy the
# content types of the files it serves. The upgrade takes the fixes Debian
# published after the base image was made, so a fixed vulnerability is out of
# the image as soon as it is built, without waiting for a new base image.
RUN --mount=type=bind,from=runtime,source=/runtime-packages,target=/tmp/runtime-packages \
    apt-get update \
    && apt-get upgrade -y \
    && apt-get install -y --no-install-recommends ca-certificates curl media-types sqlite3 supervisor \
        $(cat /tmp/runtime-packages) \
    && rm -rf /var/lib/apt/lists/*

COPY --from=runtime /runtime/ /
# Fails the build when an extension cannot load: PHP only warns about it,
# on stderr as long as nothing sends its startup errors elsewhere.
RUN ldconfig \
    && test -z "$(php -d log_errors=1 -d error_log= -d display_startup_errors=0 -m 2>&1 >/dev/null)" \
    && frankenphp version > /dev/null

# The release tag the image was built from, shown on About.
ARG APP_VERSION=dev

# Defaults of a self-hosted instance; the operator's .env overrides any of
# them. Sessions and cache live in files, off the SQLite write lock the
# queue and the library share; the queue stays in the database (durable
# jobs). Logs go to stdout for `docker logs`. Thirty days of inactivity
# before a session ends, not Laravel's two hours. Caddy's admin API stays
# off: nothing here reconfigures the server at runtime, and on localhost:2019
# it would stop or rewrite the web server for any request that reaches it
# from inside the container, a webhook or a push address included.
#
# The first three repeat FrankenPHP's image, whose binaries this one runs:
# where Caddy keeps its state, and the cgo setting FrankenPHP needs.
ENV XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data \
    GODEBUG=cgocheck=0 \
    SERVER_NAME=:80 \
    CADDY_GLOBAL_OPTIONS="admin off" \
    APP_NAME=VideTrack \
    APP_ENV=production \
    APP_DEBUG=false \
    APP_VERSION=${APP_VERSION} \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/data/database.sqlite \
    VAPID_KEYS_PATH=/data/vapid.json \
    SESSION_DRIVER=file \
    SESSION_LIFETIME=43200 \
    CACHE_STORE=file \
    QUEUE_CONNECTION=database \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=warning \
    MAIL_MAILER=log

WORKDIR /app

COPY --from=vendor /app /app
COPY --from=frontend /app/public/build /app/public/build
COPY --from=frontend /app/public/sw.js /app/public/sw.js
COPY docker/prod/supervisord.conf /etc/supervisor/conf.d/app.conf
COPY docker/prod/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# The processes run as www-data (see supervisord.conf): FrankenPHP binds
# port 80 through the capability it came with, Caddy keeps its state in
# directories that user owns, and the public directory takes the storage
# symlink.
RUN mkdir -p /data/caddy /config/caddy \
        /app/storage/app/public /app/storage/framework/cache/data \
        /app/storage/framework/sessions /app/storage/framework/views /app/storage/logs \
    # Not /app/public: the served directory stays the image's, so no write the
    # app makes can land a script there. The storage link is made at boot, as root.
    && chown -R www-data:www-data /data /config /app/storage /app/bootstrap/cache

EXPOSE 80

# `/up` is Laravel's health endpoint — catches "process alive but app 500s"
# (boot half-done, cache stale), which `restart: unless-stopped` alone misses.
# Starts checking after migrations/cache warm on first boot.
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD curl -fsS http://localhost:80/up || exit 1

ENTRYPOINT ["entrypoint.sh"]
