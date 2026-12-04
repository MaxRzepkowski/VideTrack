# Upgrading VideTrack

Versions follow [SemVer](https://semver.org/). While the version starts with `0.`, a minor
release (`0.2.0`) may change behaviour; the [changelog](../CHANGELOG.md) says what changed.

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

- **`docker compose pull` updates images, not your `compose.yaml`.** The services next to VideTrack
  are in [`deploy/compose.yaml`](../deploy/compose.yaml): the `apprise` container, which sends
  notifications to Telegram, ntfy, e-mail and more, with the `APPRISE_API_URL` line that names it.
  Without them the instance offers Discord and e-mail alone; copy both into your file to offer the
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

## API changes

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

The restore checks the snapshot and keeps the database it replaces in
`/data/backups/pre-restore-<time>.sqlite`; see [Restore](administration.md#restore).

Anything logged after the upgrade is lost with the snapshot, so take a fresh
[backup](administration.md#backup) first if the instance ran for a while.
