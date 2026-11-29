<?php

namespace App\Integrations\Nuvio;

use App\Integrations\Anime\AnimeListUnavailable;
use App\Integrations\Connections\ConnectionExpired;
use App\Integrations\Connections\GrantUnavailable;
use App\Integrations\Connections\OwnServerUnavailable;
use App\Integrations\Import\ConnectionSource;
use App\Integrations\Import\Contracts\ExplainsSetup;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\Data\SetupNote;
use App\Integrations\Import\Rows\ImportRow;
use App\Library\PlaybackCompletion;
use App\Models\ServiceConnection;
use App\Support\Payload;
use App\Support\ServiceBusy;
use Closure;
use Generator;
use LogicException;

/**
 * What a Nuvio profile watched, from two change feeds: the documented way
 * to follow them, where every change is an event in order and each feed's
 * position is the highest event read. The history's feed brings what Nuvio
 * counts as watched (past 90%, or marked by hand); the progress's feed
 * brings where each playback stopped, for this instance to weigh by its own
 * rule, which counts what Nuvio may not (a stop in the credits). The two
 * name the same viewing alike and are weighed as one. A removal in Nuvio
 * leaves the viewing here.
 *
 * The first run starts where the connection said: from the moment it was
 * made, or with the whole history (every page, then the changes made while
 * the pages were read). The progress's feed starts the same way: from
 * its position as the account was connected, or with all of it (the
 * playbacks Nuvio keeps, then their changes).
 */
class NuvioSource extends ConnectionSource implements ExplainsSetup
{
    public const CODE = 'nuvio';

    /** Every quarter hour: a viewing shows up here soon after the credits. */
    public const AUTO_IMPORT_MINUTES = 15;

    public function __construct(private readonly NuvioClient $client, private readonly NuvioRows $translate) {}

    public function code(): string
    {
        return self::CODE;
    }

    public function label(): string
    {
        return NuvioClient::NAME;
    }

    public function description(): string
    {
        return __('import.movies_and_episodes_you_watched_in_nuvio', ['percent' => PlaybackCompletion::threshold()]);
    }

    public function taskLabel(): string
    {
        return __('import.import_from_nuvio');
    }

    public function connectionService(): string
    {
        return NuvioService::CODE;
    }

    public function notes(): array
    {
        return [new SetupNote(__('import.nuvio_signs_in_with_your_account'))];
    }

    public function autoImportMinutes(): int
    {
        return self::AUTO_IMPORT_MINUTES;
    }

    /**
     * @throws ConnectionExpired|GrantUnavailable|OwnServerUnavailable|NuvioUnavailable|NuvioRejected|ServiceBusy|AnimeListUnavailable
     */
    public function rows(ImportInput $input, ImportSelection $selection): Generator
    {
        $connection = $this->connection($input);

        if ($connection === null) {
            return null;
        }

        $since = $this->position($connection->stateValue('event_id') ?? $connection->setting('start_event_id'));

        if ($since === null) {
            $since = $this->client->cursor($connection, NuvioFeed::History);

            yield from $this->wholeHistory($connection);
        }

        $eventId = yield from $this->feed($connection, NuvioFeed::History, $this->translate->row(...), $since);

        $progressSince = $this->position($connection->stateValue('progress_event_id') ?? $connection->setting('start_progress_event_id'));

        if ($progressSince === null) {
            $progressSince = $this->client->cursor($connection, NuvioFeed::Progress);

            yield from $this->progressSince($connection, $this->firstPlaybackRead($connection));
        }

        $progressEventId = yield from $this->feed($connection, NuvioFeed::Progress, $this->translate->playback(...), $progressSince);

        return ['event_id' => $eventId, 'progress_event_id' => $progressEventId];
    }

    /** A feed's position as stored (where the last run stopped, or where the connection asked the first one to start); null for none. */
    private function position(?string $stored): ?int
    {
        return match (true) {
            $stored === null => null,
            ctype_digit($stored) => (int) $stored,
            // Read as none, it would bring in the whole history the user did not ask for.
            default => throw new LogicException("A Nuvio connection's position is not an event number: {$stored}."),
        };
    }

    /**
     * @return Generator<int, ImportRow>
     *
     * @throws ConnectionExpired|GrantUnavailable|OwnServerUnavailable|NuvioUnavailable|NuvioRejected|ServiceBusy|AnimeListUnavailable
     */
    private function wholeHistory(ServiceConnection $connection): Generator
    {
        $page = 1;

        do {
            $items = $this->client->history($connection, $page++);

            foreach ($items as $item) {
                $row = $this->translate->row($item);

                if ($row !== null) {
                    yield $row;
                }
            }
        } while (count($items) === NuvioClient::HISTORY_PAGE);
    }

    /**
     * Epoch milliseconds the progress is first read after, when the
     * connection holds no position for it: the start of time for the whole
     * history, else the moment the connection was made (one made before its
     * progress was followed has no position for it to start from).
     */
    private function firstPlaybackRead(ServiceConnection $connection): int
    {
        if ($this->wantsWholeHistory($connection)) {
            return 0;
        }

        return ($connection->created_at ?? throw new LogicException('A stored Nuvio connection without the moment it was made.'))->getTimestampMs();
    }

    /** Whether the user asked, connecting, for the history already in Nuvio rather than from now on. */
    private function wantsWholeHistory(ServiceConnection $connection): bool
    {
        return $connection->setting('start_event_id') === null;
    }

    /**
     * The progress last played after $sinceMs, page by page from the latest
     * moment read, a millisecond back so playbacks sharing it are not lost
     * (read twice, they are one viewing).
     *
     * @return Generator<int, ImportRow>
     *
     * @throws ConnectionExpired|GrantUnavailable|OwnServerUnavailable|NuvioUnavailable|NuvioRejected|ServiceBusy|AnimeListUnavailable
     */
    private function progressSince(ServiceConnection $connection, int $sinceMs): Generator
    {
        do {
            $entries = $this->client->progress($connection, $sinceMs);
            $latest = $sinceMs;

            foreach ($entries as $entry) {
                $latest = max($latest, Payload::int($entry, 'last_watched') ?? $latest);
                $row = $this->translate->playback($entry);

                if ($row !== null) {
                    yield $row;
                }
            }

            $next = $latest - 1;
            $more = count($entries) === NuvioClient::PROGRESS_PAGE && $next > $sinceMs;
            $sinceMs = $next;
        } while ($more);
    }

    /**
     * A change feed after $since, page by page, each upsert as $translate
     * reads it; the highest event read.
     *
     * @param  Closure(array<array-key, mixed>): (ImportRow|null)  $translate
     * @return Generator<int, ImportRow, mixed, int>
     *
     * @throws ConnectionExpired|GrantUnavailable|OwnServerUnavailable|NuvioUnavailable|NuvioRejected|ServiceBusy|AnimeListUnavailable
     */
    private function feed(ServiceConnection $connection, NuvioFeed $feed, Closure $translate, int $since): Generator
    {
        do {
            $events = $this->client->changes($connection, $feed, $since);

            foreach ($events as $event) {
                $since = max($since, Payload::int($event, 'event_id') ?? $since);
                // A removal in Nuvio stays a viewing here: the library only learns.
                $row = Payload::enum($event, 'operation', NuvioOperation::class) === NuvioOperation::Upsert ? $translate($event) : null;

                if ($row !== null) {
                    yield $row;
                }
            }
        } while (count($events) === NuvioClient::CHANGES_PAGE);

        return $since;
    }
}
