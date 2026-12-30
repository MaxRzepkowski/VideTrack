set -eu
mkdir -p bootstrap/cache storage/framework/views storage/framework/cache/data storage/framework/sessions storage/logs public
touch /data/library.sqlite
php artisan migrate --force -q
php tests/Browser/seed.php
chown -R 33:33 /data
chmod 2775 /data
if [ "$E2E_SUITE" = all ] || [ "$E2E_SUITE" = pwa ]; then
    # Keep both generations of hashed assets available to clients with an open tab.
    VITE_APP_NAME=Updated node node_modules/vite/bin/vite.js build --configLoader runner >/tmp/vite.log 2>&1 || { tail -16 /tmp/vite.log; exit 1; }
    cp -R public/build public/sw.js /versions/
fi
