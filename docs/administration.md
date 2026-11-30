# Administration

## User accounts

There is no admin panel. Users manage themselves, and the rare exceptions are artisan commands
run inside the container:

```sh
docker compose exec -u www-data videtrack php artisan vide:user:list
docker compose exec -u www-data videtrack php artisan vide:user:reset-password <user>
docker compose exec -u www-data videtrack php artisan vide:user:block <user> [--unblock]
docker compose exec -u www-data videtrack php artisan vide:user:delete <user>
docker compose exec -u www-data videtrack php artisan vide:user:promote <user> [--demote]
```

`<user>` is a username or an e-mail address. A password reset ends the account's sessions and
revokes its API tokens. `-u www-data` runs the command as the user the app runs as, so the files
it leaves in storage stay writable for it.

The status of a user's own background jobs (imports and so on) is visible to them under
**Settings → Tasks**. Administrators have **Settings → Instance** instead: what needs their
attention, the schedule with every run, and the maintenance checks (provider health, removing what
nobody holds in the catalog, clearing expired data, and on SQLite a weekly upkeep of the database
file), each with **Run now**. The upkeep compacts the file once a fifth of it and at least 50 MB lie
unused, and only while nothing waits in the queue: compacting holds the whole database for its
seconds, and needs free disk space of about twice the database meanwhile.

## Backup

The database is a single SQLite file on the `videtrack-data` volume, next to the app key
(`/data/app.key`) and the web push keys (`/data/vapid.json`). Keep the three together: stored tokens
and the addresses of notification channels cannot be read without the app key, and browsers
subscribed to notifications hear nothing under a new web push pair.

The queue and the scheduler write to the database all the time, so a plain `cp` may capture a
half-finished write. Use `.backup`, which takes a consistent snapshot:

```sh
# Consistent backup of a running instance (no downtime):
docker compose exec videtrack \
  sqlite3 /data/database.sqlite ".backup '/data/backups/manual-$(date +%F).sqlite'"

# Copy the snapshot and the keys from the volume to the host:
docker compose cp videtrack:/data/backups/manual-$(date +%F).sqlite ./backup.sqlite
docker compose cp videtrack:/data/app.key ./app.key
docker compose cp videtrack:/data/vapid.json ./vapid.json
```

The container also takes a snapshot when a start has migrations to run and keeps the last five in
`/data/backups/pre-migrate-*.sqlite`, so a failed upgrade always has a restore point.

Avatars and other user files live on a separate volume, `videtrack-storage`. Include it in your
backups:

```sh
docker run --rm -v videtrack_videtrack-storage:/s -v "$PWD":/b alpine \
  tar czf /b/storage.tar.gz -C /s .
```

## Restore

Stop the instance, put the backup on the volume and restore it with VideTrack's own command, then
start again:

```sh
docker compose stop videtrack
docker compose cp ./backup.sqlite videtrack:/data/backups/backup.sqlite
docker compose run --rm videtrack php artisan vide:backup:restore backup.sqlite
docker compose start videtrack
```

The command takes a file in `/data/backups` by its name, or any path in the container. It checks the
backup first and refuses one that is damaged or is not a VideTrack database. The database it replaces
is not deleted: it goes to `/data/backups/pre-restore-<time>.sqlite`, so a restore is undone the same
way.

Do not copy a backup over `/data/database.sqlite` by hand. After a hard stop, the database's
write-ahead log (`database.sqlite-wal`) stays beside it, and SQLite would play the old log into the
restored file. The command moves the log aside together with the database it belongs to.
