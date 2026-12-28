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

`<user>` is a username or an email address. A password reset ends the account's sessions,
revokes its API tokens and disconnects the identity providers it logs in with,
unless the instance has password login turned off. The instance's only administrator who can sign in is
not deleted, demoted or blocked unless the command is given `--force`; make another account an administrator first. `-u www-data` runs the command as the user the app runs as, so the files
it leaves in storage stay writable for it.

The status of a user's own background jobs (imports and so on) is visible to them under
**Settings → Tasks**. Administrators have **Settings → Instance** instead: what needs their
attention, the schedule with every run, and the maintenance checks (provider health, removing what
nobody holds in the catalog, clearing expired data, and on SQLite a weekly upkeep of the database
file), each with **Run now**. The upkeep compacts the file once a fifth of it and at least 50 MB lie
unused, and only while nothing waits in the queue: compacting holds the whole database for its
seconds, and needs free disk space of about twice the database meanwhile.

## Backup

Every night at 3:00 the instance backs itself up: a consistent copy of the whole
SQLite file, compressed, in `/data/backups/database/videtrack-<date>-<time>.sqlite.gz`, with a
manifest beside it (`.manifest.json`: the version that wrote it, its last migration, the number of
accounts and the copy's SHA-256, which a restore checks). A copy is written whole under a temporary
name and checked by SQLite before it takes its own; the oldest go only after it, so a night that fails
loses none of the nights before. A night without free room for the copy is skipped rather than
filling the disk. What stays: the newest copy of each of the last 7 days and of each of the last 4
weeks. With a backup every night, at most a day's work is lost.

The same night, each account gets a backup of its own: the file **Settings → Export data** downloads
as the full backup (history, lists, ratings, what it follows, the events it hid from the calendar, its
settings and profile), compressed, in
`/data/backups/accounts/<id>-<time the account was made>/videtrack-<date>-<time>.json.gz`, kept the
same way. Its owner downloads the newest from the same page. It holds no password, address, token or
notification channel, and an account that is deleted takes its backups with it. The backups of an
account a restored database no longer knows stay until the oldest backup kept would be older, about
four weeks, then go.

The two serve different mishaps. A lost or damaged database, or a failed disk, needs the database
backup and a restore of the whole instance (below). One account's mistake (a list deleted, a wrong
import) needs only that account's backup: its owner imports it on **Settings → Import** on the
running instance. An administrator restoring an account for its owner unpacks the file first
(`gunzip -k`) and imports it while signed in as that account.

An account restore adds missing entries and keeps local choices. Repeating the same import adds no
extra copies, even when two attempts ended at the same time. A date without a time stays on the
same calendar day across time zones. A timed entry keeps its instant. An open attempt can coexist
with a finished one, including a restart at zero. Older files without a last change date use the
start date for both. Entries without a recognized source are marked as imported from VideTrack.

The file includes manual follows and mutes. Collections and queued creator updates rebuild automatic
follows from the current catalog. A provider must be available to restore its titles. Preferences
for a disabled module can still be restored and take effect when the module is enabled. The report
counts tracking choices by title type and content filters by provider. An invalid choice is listed
by its key and leaves the other choices intact. The browser supplies its own detected time zone.

**Settings → Instance → Maintenance** shows the last backup, the directory and its free space, and
whether the backups lie on the same disk as the database. A copy older than two days, a skipped night
or a directory the instance cannot write to shows under **Needs attention**. **Run now** makes a copy
on the spot.

| Variable | Default | |
|---|---|---|
| `BACKUPS_DIRECTORY` | `/data/backups` | where the nightly backups go; mount another disk into the container and point this at it |
| `BACKUPS_ENABLED` | `true` | `false` stops the nightly backups, for an instance backed up by other means |

A backup on the same disk as the database goes down with it. Copy the backups to another machine
too, following the 3-2-1 rule (three copies, on two kinds of storage, one away from home): for
example `restic` or `rclone` with encryption, run by the host's own scheduler on the backups
directory. The backups hold every account's data in the clear; the instance makes them readable by
its own user alone.

The backups leave out the app key (`/data/app.key`) and the web push keys (`/data/vapid.json`) on
purpose: a stolen backup then does not reveal the stored tokens. Copy the two files once, somewhere
safe, and keep them with the backups. Stored tokens and the addresses of notification channels
cannot be read without the app key, and browsers subscribed to notifications hear nothing under a new
web push pair.

```sh
docker compose cp videtrack:/data/app.key ./app.key
docker compose cp videtrack:/data/vapid.json ./vapid.json
```

For a copy at another moment, `.backup` takes a consistent snapshot of the running instance (a plain
`cp` may capture a half-finished write):

```sh
docker compose exec videtrack \
  sqlite3 /data/database.sqlite ".backup '/data/backups/manual-$(date +%F).sqlite'"
```

The container also takes a snapshot when a start has migrations to run and keeps the last five in
`/data/backups/pre-migrate-*.sqlite`, uncompressed, so a failed upgrade always has a restore point at
hand.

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
docker compose run --rm videtrack php artisan vide:backup:restore videtrack-20261130-030000.sqlite.gz
docker compose start videtrack
```

The command takes a nightly backup or a file in `/data/backups` by its name, or any path in the
container; one from elsewhere goes on the volume first
(`docker compose cp ./backup.sqlite videtrack:/data/backups/backup.sqlite`). It unpacks a compressed
backup and checks its manifest when present. It verifies the SQLite file and the VideTrack schema
on a private copy before replacing anything. If you have a raw SQLite backup with a matching
`-wal` file, keep both files together under their original names. The log may hold committed
changes that have yet to reach the main file. Allow enough space for the uncompressed copy.
The command keeps the previous database and any matching log beside it in
`/data/backups/pre-restore-<time>.sqlite`. Use the same command to undo the restore.

The restore discards the jobs in the backup and marks unfinished runs as interrupted. At startup,
the scheduler queues a fresh run for a recurring task interrupted in its current time slot. It skips
slots that already have a finished run. Old imports and individual deliveries are not replayed.

When the previous database is readable, the restore carries over its notification history and
daily digest times for matching accounts. If the disk was lost, the backup cannot tell which
messages went out afterwards. The command warns you and the scheduler catches up on the current
slot. Some notifications may arrive twice.

Do not copy a backup over `/data/database.sqlite` by hand. After a hard stop, the database's
write-ahead log (`database.sqlite-wal`) stays beside it, and SQLite would play the old log into the
restored file. The command moves the log aside together with the database it belongs to.
