# API

VideTrack serves a versioned REST API at `/api/v1`, meant for your own scripts and tools.
VideTrack's own pages use the very same API.

## Tokens

Create a token in **Settings → API**. It is shown once, always carries `read`, optionally
`write`, and may be given an expiry date. Send it as a bearer token:

```sh
curl -H "Authorization: Bearer <token>" https://your-host/api/v1/me
```

Tokens start with `vt_`, so secret scanners recognize one committed by mistake.

## Examples

```sh
# Mark a movie watched, right now:
curl -X POST -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"watched_at":"now"}' https://your-host/api/v1/media/movie/603/plays

# Rate an episode (refs may contain colons, they travel in the path):
curl -X PUT -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"rating":9}' https://your-host/api/v1/media/episode/1399:1:1/rating
```

## What it covers

Reading: your profile, search (in one catalog by `scope`, or for one `type` with the catalog serving it
found for you; `limit` keeps the first results, as search is not paged, and `meta.total` counts them all), many titles by name at once with
your state for each (`lookup`) or by their ids in other catalogs (`lookup/ids`: IMDb, TheTVDB, Wikidata, Goodreads, ISBN, Steam, or a catalog's own), one
title's details and history (`plays`: the entries on that title, season or episode alone, the ones you
edit; `history`: those and every entry under it, a show's episodes with it, a page at a time), your library (`history`, `ratings`, `favorites`, `progress`, each also
only what you rated at least so high; `history` of shows or seasons lists the shows and seasons you
watched episodes of, and `by=title` lists each title once, a show for all its episodes), the next
episode of every show you watch (`up-next`), your lists (one list's positions a page at a time, searched,
filtered and sorted as on its page), the release calendar (from a day, to a day or
for a number of `days`), every premiere you count down to, years ahead (`countdowns`), your statistics for a year, a range of
days or the whole history (`statistics`, each section of the statistics page on its own), what is
trending, popular and coming up in a type (`discover`), suggestions and notifications, and the titles of a
person, a company or a network, each once with your state and what they did on it (`credits`), and the
parts of a collection (a film saga, a game or book series) in its order, with your state (`collections`). Search, a
creator's titles and the popular and coming-up lists of `discover` keep to your adult content setting
(Settings → Preferences), as the pages do; `lookup` names titles you already know, so it finds them whatever
that setting, as an import does.

The calendar places an episode with a broadcast time on the day it airs in your time zone.
Across the International Date Line this can be two calendar days away from its `releaseDate`.
When the duration is known, the broadcast carries `extra.runtime` in minutes.
An episode without a time stays on its `releaseDate`.

With `write`: plays, ratings, status, progress, favorites, list membership (all of a title's lists
at once, one list at a time, or up to 25 titles onto one list in one call, in the order given), rewatch cycles, the
release bell (titles, people, companies, networks, collections), people, companies and networks on lists,
and list management (`PATCH lists/{list}` changes only the fields it sends).

Read `GET library/archived` to see the titles, seasons and episodes you keep after a catalog removes them.
For an archived episode, look up `show:{media.extra.removedFromShow}` in `meta.choices`. Each choice
includes the current episode's `id` and `ref`. A non-null `suggestedId` identifies a possible match.
After confirming the choice, send its values as `target_id` and `target_ref` to
`POST media/episode/{ref}/history/moves`, using the archived episode's ref in the path.
This combines your plays, favorites and list entries. The destination rating wins if both episodes
have one. If the selection is stale, read the archive again before choosing.

To add a person to one of your custom lists, send `PUT people/{provider}/{ref}/lists/{list}` with no body.
Other lists stay unchanged, and repeating the request keeps the person's place. To replace all memberships,
send `PUT people/{provider}/{ref}/lists` with `list_ids`. Both return the resulting IDs in `data.listIds`
and the creator's state in `creatorStates`. For a company or network, use `companies` or `networks`
in place of `people`. The Backlog takes titles only.

A status (`PUT media/{type}/{ref}/status`: `dropped`, `on_hold`, `in_progress` for a title that counts its progress, or null)
changes the current attempt wherever it stands. Repeating a drop leaves it in place. Resuming a dropped
title restores the hours or page the drop kept and removes the drop from the history. Logging a session,
episode or reading position also resumes it. Marking it watched turns the drop into a completion. On a completed
film or title with a progress counter, `dropped` turns the completion into the drop, and `on_hold` or
`in_progress` takes the completion out of the history and reopens the attempt. A show is in progress
through its episodes. Dropping the show keeps those viewings.

To change a completion, read `GET media/{type}/{ref}/plays` and send the latest entry's `id` as `play_id`,
for example `{"status":"dropped","play_id":42,"dropped_at":"2026-02-01"}`. Omit `play_id` for an open
attempt, a new title, a show, a skip or a clear. A missing or stale completion ID returns 422 on
`play_id`. Read the history again and confirm the intended entry before making a new change.

An earlier date is allowed. History is ordered by time, then by entry ID. If dating a drop earlier leaves a
later completion, the title still shows as completed. Repeating the drop with the same ID leaves both entries
alone. In MCP, get the ID with `get_history` and pass it to `set_status`.

A started, unfinished season inherits the show's current hold or drop unless it has its own status.
Clearing an inherited status clears it on the show. Clearing a season's own status leaves the show alone.
Read the resulting state before clearing again. A second clear can remove a different status, such as a
drop revealed when a hold ends.

A new attempt goes beside the history with `POST media/{type}/{ref}/attempts`, everything recorded so far
staying as it is, a drop included: a show begins a new viewing cycle; any other title takes the new attempt's
`status`, `in_progress` (from zero, the default for a title that counts its progress) or `on_hold`, or `completed` (the
default for a film) or `dropped`, a closed one dated at `watched_at` with its `amount`. One attempt is open at
a time. A title's `state.canStartOver` says whether it can start over. `new_attempt` on `POST …/plays`
records a completion beside a drop as well.

A show is watched again from the start with `POST media/{type}/{ref}/cycles`; `DELETE` on the same path cancels
the newest rewatch, deleting what it recorded (a pause set during it included). Send the `cycle` you saw in the
show's state: once that cycle is no longer the newest, a repeated or late cancel is refused (422) instead of
canceling the one before. Without `cycle` the newest one goes, whichever it is.

For `PUT media/{type}/{ref}/progress`, send exactly one amount in the title's unit. Use `add` for a positive
increment or `set` for the new total, including zero. The other field may be absent or null. Sending both
amounts or neither returns 422 and leaves the attempt untouched. Reaching the last page, chapter or issue
finishes the title once. On a finished title with no attempt open, reaching the end again records nothing.
A reread starts below the end.

### Earlier episodes

A show can be logged from half way. While the user has no history in it, `GET media/{type}/{ref}/plays/earlier`
on an episode answers how many aired episodes come before it (`count`), and the `first` and `last` of them. `data`
is null when there are none, once the show has any entry (watched or skipped), or when the stored show does not
hold the episode yet. Send `"mark_earlier": true` with that episode's `POST …/plays` to mark them along with it.
`watched_at` dates them all: one moment for every episode, or each one's own release date with `release`. Specials
are left out. In a show with history the episode is marked alone, and its gaps stay. `meta.created` counts every
entry made. `states` carries the episode you named, its season and its show, not each earlier one.

### Comic issues

Use `GET media/comic/{ref}?issue_number=500` to look up a printed number. Only this query adds
`meta.issues`. It can contain several matches, including variants. Use the returned `ref` with
`media/issue/{ref}`. Printed numbers can include letters or start at zero.

- Send `{"watched_at":"now","next_issue":true}` to `POST media/comic/{ref}/plays` for the first available issue that has
  neither been read nor skipped. Send `{"watched_at":"now","all_issues":true}` to record the remaining issues separately.
- To read one specific issue, send a `watched_at` timestamp to `POST media/issue/{ref}/plays`. On the first read, `ask_earlier: true`
  can return HTTP 409 with `meta.earlierIssues` and leave the library unchanged. Retry without that flag.
  Include `drop_earlier` with the exact returned count only if the reader chose to skip those issues.
  Otherwise they remain unread. Repeating a read adds another dated entry.
- An older position of N issues represents the first N in reading order. Those reads have no invented
  dates. Once the library tracks individual issues, `PUT media/comic/{ref}/progress` cannot replace
  that history with a counter. Use issue actions or start a new reading cycle on the series.

## Shape of the answers

- Answers are JSON in camelCase, always under `data` (a resource or a list of them), with `meta`
  where there is something to count or page. Request fields are snake_case.
- A title carries what you have done with it as its `state`.
- A title's cast and crew: `include=credits` on `GET media/{type}/{ref}` adds the head of it (the first
  12 of the cast in billing order, and its direction and writing), `GET media/{type}/{ref}/credits` the whole
  of it; while the catalog is down (`meta.fromLibrary`), what your library keeps of it. Each person carries
  the `provider` and `ref` their own titles are read at.
- A title's details (`GET media/{type}/{ref}`) carry `ids`, the title in every catalog known for it: its
  own catalog's id (`tmdb`, `igdb`, `hardcover`…; a season or an episode is numbered inside its show and
  has none) and the others its catalog gave (`imdb`, `tvdb`, `goodreads`, `isbn`, `wikidata`).
- A movie's or a show's details name its spoken languages twice under `extra`: `spokenLanguages` in English,
  `spokenLanguageCodes` as language tags (`en`, `yue`), the form `originalLanguage` has too.
- A write that changes a title also returns `states`: every state the write touched, keyed
  `type:ref`. Marking an episode watched returns the episode, its season and its show.
- Times in answers are ISO 8601 with their offset, on the instance's clock (`APP_TIMEZONE`).
- `watchedAt` of a play and of a `state`, `droppedAt` and a history entry's own time are `null` when nobody
  knows the date. Such an entry is older than every dated one. Where only the day is known, the time is that
  day's start on your calendar.
- A field that takes a time (`watched_at` of a play, `dropped_at` of a status) accepts `now`,
  `release` (the title's release date), `unknown` (kept without a date), a time with its offset (`2026-11-29T20:30:00Z`,
  `2026-11-29T21:30+01:00`), or a time or a day without one (`2026-11-29T21:30`, `2026-11-29`), read
  on your own clock: the time zone in Settings → Preferences, else the one your browser last reported,
  else the instance's. Seconds are optional, a day means its start, times are kept to the minute and
  may not lie in the future. A local time skipped by a clock change returns 422. For a time
  that occurs twice, send its offset to choose which occurrence you mean.
  `release` uses each item's release day on your calendar. A future release returns 422
  for a completion or a title drop. Skipping a part before it airs records the skip now.
  If the release date is unknown, `dropped_at` falls back to now and `watched_at` returns 422.
- `PATCH plays/{play}` corrects one entry: `watched_at`, `amount`, or both. What you leave out stays as it is, and
  a null `amount` clears it. The entry keeps its cycle whatever its new date. Importing the same history again
  still recognizes the entry by the date it had before.
- Statistics count entries through today in your time zone. A later day in a restored history
  stays in the history and starts counting on that day. Reading time is estimated from total
  pages, chapters or issues at your pace, rounded to minutes once per unit for each total.
- A play carries `source`, where it came in from: `ui`, `api`, `import:<service>` or
  `scrobble:<server>`. Plays recorded before VideTrack kept it have `null`. A restored backup keeps
  each play's source; a play the backup has none for comes back as `import:videtrack`.
- Errors are always JSON: `{"message": …}`, plus `{"errors": {…}}` for a 422. A token without the
  needed ability gets a 403. A media type this instance does not serve (its keys are not
  configured) gets a 404. Taking a rating, plays, a status or a list off a title the instance has
  never stored is a 422 on `ref`: such a title carries none of them, and it is not fetched to find out.
- The rate limit is 240 requests per minute per user, all of their tokens together. The reads a catalog
  answers (`search`, `discover/{type}`, `GET media/{type}/{ref}` and its `credits` and `plays/earlier`, `collections/{provider}/{ref}`,
  the credits of a person, a company or a network) also share a limit of 120 a minute. `lookup`,
  `lookup/ids` and adding titles to a list (`POST lists/{list}/items`) are also charged per title, since
  each title may be fetched from its catalog: 120 titles a minute each, counted apart, so looking titles
  up and then adding them is not charged twice.
- `lookup/ids` takes up to 25 ids, each with its `source` and the `type` it names (an IMDb id names a
  film or a show alike), and answers each in the order given: `media` and `ids` when it was found (every
  id the title goes by, the one asked for too where its catalog keeps none of that source),
  `unavailable` when its catalog could not be asked. An id once looked up is remembered, so asking
  again costs the catalogs nothing.
- A creator's titles (`GET people|companies|networks/{provider}/{ref}/credits`) come in the catalog's
  order (for films and books, the most popular first), a page at a time: ask for the next `page` while
  `meta.hasMore` is true. A person's pages hold 100 titles; filter them by `type` and `department`, and
  `sort=release` lists them oldest first instead. A company's or a network's pages are the catalog's
  chunks, filtered by `type` and `role` one chunk at a time, so a filtered page may be empty while more
  follow. A filter that does not belong to the creator gets a 422.
- Adding titles to a list answers each title once, in the order first given, with its `outcome`: `added`,
  `present` (on the list already; it keeps its place), `not_found` (its catalog does not know the
  ref) or `unavailable` (its catalog could not be asked; when it was down or busy, asking again later
  may do). `meta` counts each outcome and gives the list's `itemsCount`; `states` holds the titles from
  the call that are on the list.

## MCP server for AI assistants

The same token connects an AI assistant (Claude, or any client of the
[Model Context Protocol](https://modelcontextprotocol.io)) to your library at `/api/mcp`. Settings → API
shows the full address. The assistant can then do almost anything you do in VideTrack: say what you
watch next or what comes out this week, check which of twenty films you have seen, tick off an
episode, rate a film, drop a show, or build a list for you.

Each tool calls the API above, so it follows the same rules and records what it writes with the source
`api`. Its answers are compact: no pictures but a title's own poster and backdrop where you asked for that title (`get_title`,
`find_by_ids`, `check_titles`), a field that is false or empty is left out, and a write on one
title carries that title's state once, on the title, with `states` holding only the others it moved. A token
without `write` sees only the reading tools.

| Reading | |
|---|---|
| `search` | titles, people, companies or collections by name |
| `check_titles` | up to 25 titles by name and year at once, each with your state |
| `find_by_ids` | up to 25 titles by their ids in other catalogs (IMDb, TheTVDB, Wikidata…), each with your state and all its ids |
| `get_title`, `get_history` | one title in full, with its ids in other catalogs and, on request, the head of its cast and crew; every time you watched it, on a show or season every episode too |
| `get_cast` | the whole cast and crew of a title |
| `get_credits` | the titles of a person, a company or a network, each with your state |
| `get_collection` | the parts of a film saga or a game or book series, in order, each with your state |
| `get_library` | your history, ratings, favorites or titles in progress, a page at a time, also only what you rated at least so high |
| `get_up_next`, `get_calendar` | the next episode of each show; releases day by day (a week by default) |
| `get_countdowns` | every premiere you count down to, soonest first, years ahead |
| `get_statistics` | your statistics for a year, a range or the whole history, a section at a time; two calls compare two periods |
| `get_trending` | what is trending, popular and coming up in a type, with your state for each |
| `get_lists`, `get_list` | your lists (the Backlog among them) and what is on one, a page at a time |
| `get_suggestions`, `get_notifications` | your suggestions; your notifications |

| Writing (`write`) | |
|---|---|
| `mark_watched`, `unmark_watched`, `delete_history_entry` | log a viewing (or the next episode of a show); take it back |
| `update_history_entry` | the date of one viewing, or what it took |
| `rate`, `remove_rating`, `set_favorite`, `set_status`, `log_progress` | rating, favorite, the status of the current attempt, pages or hours |
| `follow_releases`, `follow_creator` | the release bell on a title, a person, a company, a network or a collection |
| `start_rewatch`, `cancel_rewatch` | watch a show again from the start |
| `start_over` | a new attempt beside the history: a new cycle of a show, another playthrough, reading or viewing |
| `create_list`, `update_list`, `delete_list`, `remove_from_list` | your lists |
| `add_to_list` | up to 25 titles onto a list in one call, in the order given |
| `reorder_list_items`, `move_list_item`, `reorder_lists`, `duplicate_list` | the order of what is on a list (all of it, or one item to a place), the order of your lists, a copy of a list |
| `mark_notifications_read` | one notification, or all |

Each API call a tool makes counts against the rate limit. `update_list` makes one
`PATCH /api/v1/lists/{list}` request and leaves omitted fields unchanged.
`search`, `get_title`, `get_cast`, `get_credits`, `get_collection` and `get_trending` also count against the 120 catalog lookups a minute your
account has; `check_titles`, `find_by_ids` and `add_to_list` each have 120 titles a minute of their own.

Claude Code:

```sh
claude mcp add --transport http videtrack https://your-host/api/mcp \
  --header "Authorization: Bearer <token>"
```

A client that can only start local servers (Claude Desktop's config file, for one) reaches it through
[`mcp-remote`](https://www.npmjs.com/package/mcp-remote):

```json
{
  "mcpServers": {
    "videtrack": {
      "command": "npx",
      "args": ["mcp-remote", "https://your-host/api/mcp", "--header", "Authorization:${AUTH_HEADER}"],
      "env": { "AUTH_HEADER": "Bearer <token>" }
    }
  }
}
```

For an instance on the same computer, write `http://127.0.0.1:8080/api/mcp`, not `localhost`: Docker
publishes the port on IPv4, and some clients try `localhost` over IPv6 first and fail to connect. Over
plain `http://` to any other address, `mcp-remote` also needs `--allow-http`.

An operator who does not want it sets `MCP_ENABLED=false`; the API stays open.

## Full reference

[`openapi.json`](api/openapi.json) (OpenAPI 3.1). Open it in any OpenAPI tool (Swagger Editor,
Postman, Bruno, Insomnia) to browse every endpoint; to try one, set the server to your instance's
address followed by `/api/v1`.

# Webhooks

The other way round: VideTrack tells an address of yours (n8n, Home Assistant, a script) what
happens in your library, seconds after it happens. Add one in **Settings → Webhooks**, pick the events
it hears about, and press **Generate** for its signing secret, which your receiver needs to check
messages (it is shown only until you save). An address in your home network works too; one that leads
to the server VideTrack runs on (`localhost`, another container beside it) takes an administrator
account, or its host listed by the operator in `INTEGRATION_PRIVATE_HOSTS`.

Each message is a `POST` of JSON, signed as [Standard Webhooks](https://www.standardwebhooks.com)
defines it:

```
POST <your address>
content-type: application/json
webhook-id: 019a7c3e-…
webhook-timestamp: 1763500443
webhook-signature: v1,…

{"type":"rating.changed","timestamp":"2026-11-18T21:14:03+00:00","source":"ui","data":{…}}
```

- `type` says what happened, `timestamp` when (for a change to your library, when VideTrack made the
  message, normally seconds after; a play's own time is its `watchedAt`), `data` what changed: titles,
  plays and notifications in the same shapes the API answers with.
- `source` says where a change to your library came from: `ui`, `api`, or `scrobble:<server>`.
  An import never sends anything.
- `webhook-id` stays the same when a message is tried again, so a receiver can drop a repeat. For a
  notification it is the notification's own id in the API.

## Events

| Group                 | `type`                                 | `data`                                                                                    |
| --------------------- | -------------------------------------- | ----------------------------------------------------------------------------------------- |
| Watching and progress | `play.recorded`                        | `media` (what was marked), `plays` (each with its `media`); one message for a whole batch |
|                       | `play.removed`                         | `media`, `playIds`                                                                        |
|                       | `progress.logged`                      | `media`, `added` (a session) and `set` (a correction), one of them null, `progress`       |
|                       | `rewatch.started`                      | `media`, `cycle`                                                                          |
| Ratings               | `rating.changed`                       | `media`, `rating` (1–10), `previous`                                                      |
|                       | `rating.removed`                       | `media`                                                                                   |
| Favorites             | `favorite.changed`                     | `media`, `favorite`                                                                       |
| Status                | `status.changed`                       | `media`, `status`, `previous`                                                             |
| Lists                 | `list.item_added`, `list.item_removed` | `list` (`id`, `title`), `media`, `person`, `company`: one of the last three is filled     |
| Notifications         | `notification.created`                 | `notification`, as `GET /api/v1/notifications` lists it                                   |
|                       | `webhook.test`                         | the **Send a test message** button                                                        |

## Checking the signature

The signature is an HMAC-SHA256, in base64, of `<webhook-id>.<webhook-timestamp>.<raw body>`, keyed
with the secret's base64 part after `whsec_`. The Standard Webhooks libraries do it for you:

```js
import { Webhook } from 'standardwebhooks';

// Throws unless the message came from your instance, unchanged, within the last few minutes.
const event = new Webhook(secret).verify(rawBody, headers);
```

```python
from standardwebhooks.webhooks import Webhook

event = Webhook(secret).verify(raw_body, headers)
```

Without a library, the check in plain Node.js (in an n8n Code node, allow the module with
`NODE_FUNCTION_ALLOW_BUILTIN=crypto`). It needs the body exactly as it arrived, not parsed and
written out again, and turns away a message more than five minutes old, which is what stops a
recorded one being played back:

```js
const crypto = require('crypto');

function fromVideTrack(secret, headers, rawBody) {
    const sentAt = Number(headers['webhook-timestamp']);
    if (!Number.isFinite(sentAt) || Math.abs(Date.now() / 1000 - sentAt) > 5 * 60) return false;

    const key = Buffer.from(secret.slice('whsec_'.length), 'base64');
    const signed = `${headers['webhook-id']}.${sentAt}.${rawBody}`;
    const expected = Buffer.from('v1,' + crypto.createHmac('sha256', key).update(signed).digest('base64'));

    return headers['webhook-signature']
        .split(' ')
        .some((candidate) => candidate.length === expected.length && crypto.timingSafeEqual(Buffer.from(candidate), expected));
}
```

**Home Assistant:** an automation with a webhook trigger, its address
`http://<home-assistant>:8123/api/webhook/<webhook_id>`. Home Assistant does not check signatures;
`trigger.json` is the message:

```yaml
triggers:
    - trigger: webhook
      webhook_id: videtrack-library
      allowed_methods: [POST]
conditions:
    - condition: template
      value_template: "{{ trigger.json.type == 'play.recorded' }}"
actions:
    - action: light.turn_on
      target: { entity_id: light.living_room }
      data: { brightness_pct: 80 }
```

## Delivery

- A title or a list deleted before the message was made goes as `null`.
- Any `2xx` answer counts as delivered. A redirect is not followed: update the address instead.
- A receiver that is down (`5xx`, no connection) is tried again after a minute and after five; one
  that says it is busy (`429`) a few seconds later. Any other `4xx` is not tried again.
- A `410 Gone` switches the webhook off. Every other failure only shows on the settings page,
  beside **Send a test message**.
