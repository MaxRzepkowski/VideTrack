<?php

namespace App\Users\Statistics;

use App\Accounts\UserCalendar;
use App\Catalog\MediaTypeRegistry;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Library\WatchCycleResolver;
use App\Models\LibraryEntry;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\QueryRow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use stdClass;

/**
 * What each title of a statistics period ended it as: finished, dropped, on
 * hold or still in progress — the set the page's marks, ratings and tiles
 * all count.
 */
final readonly class PeriodMarks
{
    public function __construct(private MediaTypeRegistry $types) {}

    /**
     * The period's titles, each with what it ended the period as. A title is
     * the period's when something of it counts in the period (see
     * UserHistory) or the user marked it then: finished it, dropped it, or
     * put it on hold. Parts roll up into their title, so a show counts once
     * however many episodes it had. The latest mark in the period wins; a
     * title without one is still in progress.
     *
     * A title is finished when its own entry was (a film, a game), or — one
     * watched part by part (a show) — when the library has it as watched
     * with its last part in the period, as the library stands today: a show
     * that got a new season since is no longer finished. A hold has no
     * history, only the open attempt's state, so a title is on hold in the
     * period when it is on hold today and was put there in it.
     *
     * @return array<int, array{type: string, mark: TitleMark}> root id => its type and mark
     */
    public function of(User $viewer, StatisticsScope $scope): array
    {
        /** @var array<int, array{type: string, mark: TitleMark, at: int}> $titles */
        $titles = [];

        $lastMarks = [];
        foreach ($scope->shown as $entry) {
            if ($entry->countsTitle) {
                $titles[$entry->rootId] ??= ['type' => $entry->rootType, 'mark' => TitleMark::InProgress, 'at' => PHP_INT_MIN];
            }

            if ($entry->itemId === $entry->rootId) {
                $lastMarks[$entry->rootId] = $entry;
            } elseif ($entry->completed && ($lastMarks[$entry->rootId] ?? null)?->priorReading) {
                // Only a migrated reading gives way to a later part. An
                // episode or issue cannot reopen a title on its own.
                unset($lastMarks[$entry->rootId]);
            }
        }

        $mark = function (int $rootId, string $type, TitleMark $mark, ?CarbonImmutable $at) use (&$titles): void {
            // A mark without a date is older than every dated one.
            $stamp = $at?->getTimestamp() ?? PHP_INT_MIN;
            if ($stamp >= ($titles[$rootId]['at'] ?? PHP_INT_MIN)) {
                $titles[$rootId] = ['type' => $type, 'mark' => $mark, 'at' => $stamp];
            }
        };

        foreach ($lastMarks as $entry) {
            $mark($entry->rootId, $entry->rootType, match ($entry->outcome) {
                PlayOutcome::Completed => TitleMark::Completed,
                PlayOutcome::Dropped => TitleMark::Dropped,
            }, $entry->at);
        }

        $calendar = UserCalendar::of($viewer);

        foreach ($this->finishedContainers($viewer, $scope->type) as $rootId => [$type, $at]) {
            if ($scope->includes($calendar->day($at))) {
                $mark($rootId, $type, TitleMark::Completed, $at);
            }
        }

        foreach ($this->holds($viewer, $scope->type) as $rootId => [$type, $at]) {
            if ($scope->includes($calendar->day($at))) {
                $mark($rootId, $type, TitleMark::OnHold, $at);
            }
        }

        return array_map(fn (array $title): array => ['type' => $title['type'], 'mark' => $title['mark']], $titles);
    }

    /**
     * The title types to look at: the chosen one, or every type a title is
     * stored under, narrowed to those that can be `$of`.
     *
     * @param  list<string>  $of
     * @return list<string>
     */
    private function typesAmong(array $of, ?string $type): array
    {
        return $type === null ? $of : array_values(array_intersect($of, [$type]));
    }

    /**
     * Titles watched part by part that the library has as watched through,
     * with the moment their last part was finished, null when no part has a date.
     *
     * @return array<int, array{0: string, 1: CarbonImmutable|null}> root id => [type, when]
     */
    private function finishedContainers(User $viewer, ?string $type): array
    {
        $containers = $this->typesAmong($this->types->containerRootCodes(), $type);

        if ($containers === []) {
            return [];
        }

        // A date-only entry can trade places with a timed one on the
        // viewer's clock. Maximise after dating the current cycle's parts.
        $finished = LibraryEntry::query()->finishedTitlesOf($viewer)
            ->join('media_items', 'media_items.id', '=', 'library_entries.root_id')
            ->whereIn('media_items.type', $containers)
            ->select('library_entries.root_id', 'media_items.type');

        $rows = Play::query()->onCalendar(UserCalendar::of($viewer))
            ->where('plays.user_id', $viewer->id)
            ->where('plays.outcome', PlayOutcome::Completed)
            ->join('media_items as parts', 'parts.id', '=', 'plays.media_item_id')
            ->join('media_items as parents', 'parents.id', '=', 'parts.parent_id')
            ->whereNull('parts.gone_at')->whereNull('parents.gone_at')
            ->join('library_entries as series', fn (JoinClause $join) => $join
                ->on('series.user_id', '=', 'plays.user_id')
                ->on('series.media_item_id', '=', 'parents.id'))
            ->where('series.progression', true)
            ->joinSub($finished, 'finished', 'finished.root_id', '=', 'series.root_id')
            ->whereRaw('coalesce(plays.watch_cycle_id, 0) = '.WatchCycleResolver::activeCycleSql('plays.user_id', 'series.root_id'))
            ->groupBy('finished.root_id', 'finished.type')
            ->selectRaw('finished.root_id, finished.type, max(plays.calendar_at) as at')
            ->toBase()
            ->get();

        return $this->moments($rows);
    }

    /**
     * Titles on hold today, with the moment they were put there.
     *
     * @return array<int, array{0: string, 1: CarbonImmutable|null}> root id => [type, when]
     */
    private function holds(User $viewer, ?string $type): array
    {
        $rows = MediaUserState::query()
            ->where('media_user_states.user_id', $viewer->id)
            ->where('media_user_states.status', MediaUserStatus::OnHold)
            ->join('media_items', 'media_items.id', '=', 'media_user_states.media_item_id')
            ->whereIn('media_items.type', $this->typesAmong($this->types->titleCodes(), $type))
            ->selectRaw('media_user_states.media_item_id as root_id, media_items.type as type, media_user_states.updated_at as at')
            ->toBase()
            ->get();

        return $this->moments($rows);
    }

    /**
     * @param  Collection<int, stdClass>  $rows  with `root_id`, `type` and `at`
     * @return array<int, array{0: string, 1: CarbonImmutable|null}>
     */
    private function moments(Collection $rows): array
    {
        $moments = [];

        foreach ($rows as $row) {
            $moments[QueryRow::int($row, 'root_id')] = [QueryRow::text($row, 'type'), QueryRow::momentOrNull($row, 'at')];
        }

        return $moments;
    }
}
