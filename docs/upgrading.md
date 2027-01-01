# Upgrading VideTrack

Versions follow [SemVer](https://semver.org/). While the version starts with `0.`, a minor
release (`0.2.0`) may change behavior; the [changelog](../CHANGELOG.md) says what changed.

## Upgrade

```sh
docker compose pull
docker compose up -d
```

On start the container:

1. refuses to start on a database a newer version has migrated, and says so in its log (see
   [Going back](#going-back));
2. when the new version has migrations to run, takes a consistent snapshot of the database into
   `/data/backups/pre-migrate-<version>-<time>.sqlite`, where `<version>` is the version that ran on it
   before (left out when the database does not say), and refuses to start if it cannot. The last five
   are kept. A start whose migration fails takes no new one, so the snapshot from before the upgrade
   stays however often the container restarts;
3. runs the migrations;
4. rebuilds the library's read model, refreshes the database's query planner statistics, puts the jobs
   a stop cut short back in the queue and catches up on scheduled work it missed while it was down.

`docker compose ps` shows `healthy` once the app answers.

Account addresses are kept in lower case, so signing in and resetting a password work whatever the case
typed. If the log says the start stopped on **account addresses that differ only by case**, two accounts
share one address in different case; the log names them. Go back to the version you came from as in
[Going back](#going-back), keep one account per address (change the others' address in their Settings →
Profile, or delete them with `vide:user:delete`), and upgrade again.

If the disk fills up, free space and restart the instance. If a migration still fails because
a table or column already exists, stop the instance and follow [Going back](#going-back) with
the snapshot taken before this upgrade. Retry the upgrade from the restored database.
Use a completed `pre-migrate-*.sqlite` file. An empty file left by an older build or a file
ending in `.part` cannot be used for recovery.

## Notification delivery

Before upgrading from 0.7.0, let pending instant notifications finish sending. Older queued
messages lack the inbox identifier that links each delivery to its channel. VideTrack skips those
jobs after the upgrade. Their entries stay in the inbox.

Changing the address of an existing channel also redirects pending messages to that address.
If the new destination has a different audience, check the pending messages before switching.

## Calendar and RSS subscriptions

Starting with 0.8.0, VideTrack uses the stored title or episode to identify a release in iCal and
RSS. Renumbering an episode or reordering a game's platforms now keeps the same identifier.
The first sync after upgrading can show a release twice or mark it unread again while your client
still holds the old identifiers. The subscription address stays the same. If duplicate calendar
entries persist, remove the subscription from your calendar app and add it again using the same address.

## Viewings without a date

A viewing, a reading or a drop can now be kept without a date. API v1, the outgoing webhook and the MCP
server then send `null` as its `watchedAt` or `droppedAt`, also for a title that is watched or dropped. Where
only the day is known, they send that day's start on your calendar instead of 12:00 UTC. Check that your
scripts and automations accept both.

Imports no longer make a date up. An entry the service gives no date for, or only the day it was ticked off
on a list, arrives without one. Entries imported earlier keep their dates, except viewings from Trakt dated
January 1, 1970: that is how Trakt writes an unknown date, and the upgrade clears it.

## Choosing when to upgrade

`compose.yaml` follows `latest`, the newest release. To upgrade only when you decide, pin a
version in `.env`:

```sh
VIDETRACK_VERSION=0.1      # 0.1.x patches only
```

Images are tagged `X.Y.Z`, `X.Y` and `latest`, one set per release.

## Settings that changed

- **`stop_grace_period: 150s` in `compose.yaml` (optional).** On a stop or an upgrade the queue worker
  gets two minutes to finish the job in hand, but Docker's own ten seconds end the container first. The
  line under the `videtrack` service, as in [`deploy/compose.yaml`](../deploy/compose.yaml), gives it
  that time. Without it nothing is lost: a job cut short runs again at the next start.
- **`HTTP_USER_AGENT` is now `VIDETRACK_USER_AGENT`.** If you set it in `.env`, rename it. During a
  web request PHP fills `HTTP_USER_AGENT` with the visitor's browser header, so an instance running
  without a cached configuration sent that header to the services it talks to.
- **`"0.0.0.0:8080:80"` instead of `"8080:80"` without a proxy.** A bare `"8080:80"` takes IPv6 too,
  and Docker hands those connections on from a private address the app trusts as a proxy, so an IPv6
  visitor can pick the address the login throttle counts. Change the line in your `compose.yaml`, or give
  the network IPv6 as in [Installation](install.md#a-home-network-without-a-proxy). An instance behind a
  reverse proxy on `127.0.0.1:8080` has nothing to change.

- **`docker compose pull` updates images, not your `compose.yaml`.** The services next to VideTrack
  are in [`deploy/compose.yaml`](../deploy/compose.yaml): the `apprise` container, which sends
  notifications to Telegram, ntfy, email and more, with the `APPRISE_API_URL` line that names it.
  Without them the instance offers Discord and email alone; copy both into your file to offer the
  Apprise services too.
- **The `apprise` container is pinned to a minor version** (`caronc/apprise:2.1`): `docker compose pull`
  brings its patches. A newer minor, with the services Apprise added, is the tag you set in `compose.yaml`.
- **`INTEGRATION_PRIVATE_HOSTS` is needed only for the server itself.** Every account may now give an
  address in the home network (a Kavita, a Home Assistant), so hosts listed there for that reason can go.
  An address that leads to the server VideTrack runs on (`localhost`, another container of the compose
  file, a cloud's metadata endpoint) stays for an administrator, or a host listed there; webhooks and
  browser notifications follow the same rule, checked again before every message. A webhook of an
  ordinary account that points at such an address (`http://homeassistant:8123` in the same compose
  file), or at the home network of an instance on the host's network (`network_mode: host`), says on
  Settings → Webhooks that it is not delivered: list its host there to keep it. The same goes for a
  container name in a network VideTrack shares with other services (a reverse proxy's): an ordinary
  account gives the service's outside or home-network address instead, or the host is listed.
- **`SCROBBLE_COMPLETION_THRESHOLD` outside 1–100 is 85.** A `0` no longer means "every stop", nor
  `101` "never"; a percent within the range reads as before.
- **`CHECK_FOR_UPDATES` is on for `true`, `on`, `yes` and `1` alone.** Any other value, `off` and `no`
  among them, turns the check off.

## API changes

- **Identify the completion when changing its status.** For a completed film or a title with a progress
  counter and no open attempt, read `GET /api/v1/media/{type}/{ref}/plays` and send the latest entry's
  `id` as `play_id` to `PUT /api/v1/media/{type}/{ref}/status` when setting `dropped`, `on_hold` or
  `in_progress`. MCP clients pass the ID from `get_history` to `set_status`. Omit the field for open
  attempts and for clears. A missing or stale ID returns 422. Check the history again before choosing
  a different entry. A retry of the same drop must keep the original ID, even if the date changed.
- **Send one progress amount per request.** For `PUT /api/v1/media/{type}/{ref}/progress` and the MCP
  tool `log_progress`, use `add` for a session or `set` for a total, including zero. Omit the other field
  or pass null. Clients sending both amounts or neither receive a validation error. To replace the
  total, send only `set`.
- **Check the visible status before clearing it again.** Removing a hold can reveal an earlier drop.
  Repeating the clear can undo that drop. The MCP tool `set_status` no longer advertises all calls as
  safe to retry. Reconnect MCP clients to refresh the tool descriptions and retry hints.
- **`GET /api/v1/lists/{list}` serves its positions a page at a time.** `data.items` holds one page (25
  unless `per_page` says up to 100), `meta` and `links` describe it as on `GET /api/v1/library`, and `page`
  walks it; `data.itemsCount` is still the whole list. A script that read the whole list from one answer
  walks the pages until `meta.lastPage`. The same call now takes the list page's search, filters and sort
  (`q`, `type`, `genre`, `from`, `to`, `hide_rated`, `hide_completed`, `sort`, `dir`), and
  `PUT /api/v1/lists/{list}/items/{item}/position` moves one position without the rest. The MCP tool `get_list`
  takes `page` and `per_page`, and `move_list_item` is new; an AI assistant sees them after its client reconnects.
- **A statistics tile's `minutes` is now `amount`** in `data.tiles` of `GET /api/v1/statistics` and
  `GET /api/v1/statistics/summary`, and in the MCP tool `get_statistics`. For a type that is read it never held
  minutes but pages, chapters or issues; the minutes reading took are in `estimatedMinutes` beside it. A script
  reading `minutes` reads `amount` instead; an AI assistant sees the new description after its client reconnects.
- **A status changes the current attempt.** A session (`PUT /api/v1/media/{type}/{ref}/progress`), a status
  (`PUT …/status`) or a position a reader or a media server reports on a dropped title now resumes it where it
  was left, the hours or the page the drop kept included, and the drop leaves the history, as an episode
  watched on a dropped show already did; they used to open a new attempt beside the drop. On a completed title,
  `dropped` now turns the completion into the drop, and `on_hold` takes the completion out of the history and
  opens the attempt at its hours or page; they used to be refused, or to open a paused attempt beside the
  completion. The status takes `in_progress` for a title that counts its progress (a game, a book, a manga, a
  comic). A show watched to its end can be dropped. Marking a dropped title watched still finishes the dropped
  attempt.
- **A new attempt beside the history** is the new `POST /api/v1/media/{type}/{ref}/attempts`: a show starts a
  new viewing cycle; any other title a new attempt in the `status` given (in progress, on hold, completed or
  dropped), everything recorded so far, a drop included, staying as it is. This is the one way to keep a drop
  or to log a paused rewatch beside a completion. The MCP tool `start_over` does the same, and `set_status`
  takes `in_progress`; an AI assistant sees both after its client reconnects.
- **An attempt open on top of a drop is a new attempt.** A title whose history ends with a drop and which has
  an open session since (logged through the API before this version, or brought in by an import) now reads as
  started over: completing it adds a play beside the drop instead of turning the drop into a completion.
- **Notification clients reading `mediaTitle` in 0.7.0** can read `data.media.title` on each notification
  before and after the upgrade. Starting with 0.8.0, the separate `mediaTitle` field is gone. For example, for two
  episodes of *Orbit*, use `"data": {"media": {"title": "Arrival"}}` in place of `"mediaTitle": "Arrival"`.
  This gives the lead episode's title. Read `data.items` for the whole group. Use `subject` for the
  inbox caption (`Orbit`) and `title` for the localized headline (`2 new episodes of Orbit`).
  For a creator alert, `data.media.title` names the work and the headline names the creator.
  Treat a missing title in an older record as an empty string. These paths are relative to each entry
  in the `data` array of `GET /api/v1/notifications` and MCP `get_notifications`, or to
  `data.notification` in the `notification.created` webhook. MCP omits null fields and empty arrays,
  so an older entry may have no `media` object at all.
- **`extra.followedVia` is a list of names.** On a release that is there because of someone you follow it was
  one string, `"Keanu Reeves, HBO"`; now it is `["Keanu Reeves", "HBO"]`, so a name with a comma of its own
  stays one name. It comes with `GET /api/v1/calendar` and `GET /api/v1/countdowns`, with the MCP tools
  `get_calendar`, `get_countdowns` and `get_notifications`, and in the cards a notification keeps: `data.media`
  and `data.items` of each notification in `GET /api/v1/notifications`, `data.notification.data.media` and
  `data.notification.data.items` in the `notification.created` webhook. A script that shows it joins the names
  itself. A notification from before the upgrade lists its old line as one name. A title's `state.followVia`
  is still one string.

## Going back

A migration changes the database, and an older version cannot run on the changed one. To return to
the version you came from, restore the snapshot taken at the upgrade:

```sh
docker compose stop videtrack
docker compose run --rm --entrypoint ls videtrack -1t /data/backups
# The snapshot taken at the upgrade carries in its name the version to go back to. Then:
docker compose run --rm videtrack php artisan vide:backup:restore pre-migrate-<version>-<time>.sqlite
# Pin that version in .env (VIDETRACK_VERSION=<version>), then:
docker compose up -d
```

Keep the instance stopped until the restore finishes. The command checks a working copy of the
snapshot before replacing the database. It saves the previous database as
`/data/backups/pre-restore-<time>.sqlite`. Keep any matching `-wal` file beside it in case you need
to undo the restore. See [Restore](administration.md#restore).

Anything logged after the upgrade is lost with the snapshot, so take a fresh
[backup](administration.md#backup) first if the instance ran for a while.
