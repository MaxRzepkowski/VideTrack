<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Library\Data\HistoryState;
use App\Library\Data\WatchCycleSummary;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use App\Support\QueryRow;
use App\Support\StoredTime;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Builds the cycle-history rows shown by a container's watched modal.
 * Cycle one is implicit and therefore synthesized even when it has no plays.
 */
final readonly class WatchCycleSummaryResolver
{
    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private IssueReadings $readings,
        private IssuePreview $preview,
        private LibraryStateCalculator $calculator,
    ) {}

    /**
     * @return list<WatchCycleSummary> the newest cycle first, the implicit first one last
     */
    public function resolve(User $user, MediaItem $root): array
    {
        $cycles = WatchCycle::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $root->id)
            // By number, like every other reader of cycles: an import can create
            // cycle 3 before cycle 2, and the active one is the highest.
            ->orderBy('number')
            ->get();

        $activeCycleId = $cycles->last()?->id;
        [$subtreeIds, $airedParents, $issues] = $this->progression($user, $root);

        $stats = Play::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', $subtreeIds)
            ->groupBy('media_item_id', 'watch_cycle_id')
            ->selectRaw(implode(', ', [
                'media_item_id',
                'watch_cycle_id',
                'count(*) as entry_count',
                sprintf("sum(case when outcome = '%s' then 1 else 0 end) as completed_count", PlayOutcome::Completed->value),
                sprintf("sum(case when outcome = '%s' then 1 else 0 end) as dropped_count", PlayOutcome::Dropped->value),
                'min(watched_at) as first_play_at',
                'max(watched_at) as last_play_at',
            ]))
            ->toBase()
            ->get()
            ->groupBy(fn (stdClass $row): string => WatchCycleResolver::key(QueryRow::intOrNull($row, 'watch_cycle_id')));

        $rows = array_values($cycles
            ->map(fn (WatchCycle $cycle): WatchCycleSummary => $this->summary(
                cycle: $cycle,
                airedParents: $airedParents,
                stats: $stats[WatchCycleResolver::key($cycle->id)] ?? new Collection,
                active: $cycle->id === $activeCycleId,
            ))
            ->reverse()
            ->all());

        $counters = $this->types->hasIssues($root->type) ? $this->readings->unindexed($user, [$root->id]) : [];

        $rows[] = $this->summary(
            cycle: null,
            airedParents: $airedParents,
            stats: $stats[WatchCycleResolver::key(null)] ?? new Collection,
            active: $activeCycleId === null,
            legacy: $this->calculator->counterStates($user, $counters)[$root->id] ?? null,
            undated: $issues === [] ? [] : UndatedIssueReads::resolved($user, [$root->id => $issues], array_keys($counters)),
        );

        return $rows;
    }

    /**
     * @param  array<int, int|null>  $airedParents
     * @param  Collection<int, stdClass>  $stats
     * @param  list<int>  $undated
     */
    private function summary(
        ?WatchCycle $cycle,
        array $airedParents,
        Collection $stats,
        bool $active,
        array $undated = [],
        ?HistoryState $legacy = null,
    ): WatchCycleSummary {
        $completions = array_fill_keys($undated, 1);
        $drops = [];
        $plays = 0;
        $firstPlayAt = null;
        $lastPlayAt = null;

        foreach ($stats as $row) {
            $itemId = QueryRow::int($row, 'media_item_id');
            $entries = QueryRow::int($row, 'entry_count');
            $plays += $entries;
            // Null when no entry of the group has a date.
            $first = QueryRow::textOrNull($row, 'first_play_at');
            $last = QueryRow::textOrNull($row, 'last_play_at');
            $firstPlayAt = $first === null ? $firstPlayAt : min($firstPlayAt ?? $first, $first);
            $lastPlayAt = $last === null ? $lastPlayAt : max($lastPlayAt ?? $last, $last);

            if ($entries > 0) {
                $completions[$itemId] = QueryRow::int($row, 'completed_count');
            }

            if (QueryRow::int($row, 'dropped_count') > 0) {
                $drops[$itemId] = true;
            }
        }

        $settlement = new Settlement($completions, $drops);
        $watchedEpisodes = count(array_filter(array_keys($airedParents), fn (int $id): bool => $settlement->watched($id)));

        $airedEpisodes = count($airedParents);
        $completed = $settlement->completes($airedParents);
        if ($legacy !== null) {
            $airedEpisodes = $legacy->airedEpisodes ?? 0;
            $watchedEpisodes = $legacy->watchedEpisodes ?? 0;
            $completed = $legacy->watched;
        }

        return new WatchCycleSummary(
            number: $cycle->number ?? 1,
            cycleId: $cycle?->id,
            startedAt: $cycle?->started_at->toIso8601String(),
            watchedEpisodes: $watchedEpisodes,
            airedEpisodes: $airedEpisodes,
            plays: $plays,
            completed: $completed,
            firstPlayAt: $this->iso($firstPlayAt),
            lastPlayAt: $this->iso($lastPlayAt),
            isActive: $active,
        );
    }

    /**
     * Traverse with lightweight rows: all ids scope the history timestamps,
     * while aired parents contain only progression leaves (special branches
     * are deliberately excluded).
     *
     * @return array{list<int>, array<int, int|null>, list<int>}
     */
    private function progression(User $user, MediaItem $root): array
    {
        $ids = [];
        $airedParents = [];
        $issues = [];

        $today = UserCalendar::of($user)->today();
        $availability = $this->types->hasIssues($root->type) ? $this->preview->availability($root, $today) : [];
        foreach ($this->hierarchy->subtree($root, $today) as $node) {
            $ids[] = $node->id;

            // Legacy counters used reading order, including numbers later
            // given a future date. Availability affects only what counts.
            if ($node->inCascade && $this->types->isIssue($node->type)) {
                $issues[$node->id] = $node->number;
            }

            if ($node->inCascade && ($availability[$node->id] ?? $node->aired) && $this->types->get($node->type)->playable) {
                $airedParents[$node->id] = $node->parentId === $root->id ? null : $node->parentId;
            }
        }

        asort($issues);

        return [$ids, $airedParents, array_keys($issues)];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : StoredTime::read($value)->toIso8601String();
    }
}
