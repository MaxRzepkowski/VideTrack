set -eu
sed -i '/^\$app->handleRequest/i require "/journeys/guard.php";' public/index.php
umask 002
if [ -f /versions/sw.js ]; then
    echo realpath_cache_size=0 > /usr/local/etc/php/conf.d/journeys.ini
    cp -R /versions/build/assets/. public/build/assets/
    mkdir /versions/initial /versions/update
    mv public/build/manifest.json public/sw.js /versions/initial/
    mv /versions/build/manifest.json /versions/sw.js /versions/update/
    chown "$RUN_UID" /versions
    ln -s initial /versions/current
    ln -s /versions/current/manifest.json public/build/manifest.json
    ln -s /versions/current/sw.js public/sw.js
fi
php artisan config:cache
php artisan route:cache
# Keep SQLite's shared memory available to the read-only observer.
su -s /bin/sh www-data -c php <<'PHP' &
<?php
$db = new PDO("sqlite:/data/library.sqlite");
$db->query("SELECT count(*) FROM users");
sleep(3600);
PHP
exec su -s /bin/sh www-data -c 'frankenphp run --config /etc/caddy/Caddyfile'
