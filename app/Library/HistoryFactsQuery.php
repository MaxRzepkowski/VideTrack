<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Data\CascadeLeaf;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Library\Data\HistoryFacts;
use App\Library\Data\PlayTally;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use App\Support\Numbers;
use App\Support\QueryRow;
use Illuminate\Support\Collection;

/**
 * Reads, in a fixed number of queries, the history a set of persisted
 * positions' states are worked out from.
 */
final readonly class HistoryFactsQuery
{
    public function __construct(
        private MediaTypeRegistry $types,
        private WatchCycleResolver $cycles,
        private Hierarchy $hierarchy,
    ) {}

    /**
     * The preview already knows the released issues. A reread starts only
     * after the first cycle's counter has been anchored to issue identities.
     *
     * @param  array<int, array<int, int|null>>  $released  series id to released leaf parents
     * @return array<int, int> completed cycles by series id
     */
    public function completedIssueCycles(User $user, array $released): array
    {
        $series = [];
        foreach ($released as $root => $parents) {
            $series += array_fill_keys(array_keys($parents), $root);
        }

        $cycles = [];
        if ($series !== []) {
            $rows = Play::query()->where('user_id', $user->id)->whereIntegerInRaw('media_item_id', array_keys($series))
                ->groupBy('media_item_id', 'watch_cycle_id')->select('media_item_id', 'watch_cycle_id')
                ->selectRaw('max(case when outcome = ? then 1 else 0 end) as watched', [PlayOutcome::Completed->value])
                ->toBase()->get();
            foreach ($rows as $row) {
                $id = QueryRow::int($row, 'media_item_id');
                $cycle = WatchCycleResolver::key(QueryRow::intOrNull($row, 'watch_cycle_id'));
                $cycles[$series[$id]][$cycle][$id] = QueryRow::int($row, 'watched');
            }
            foreach (UndatedIssueReads::among($user, array_keys($series)) as $id) {
                $cycles[$series[$id]][WatchCycleResolver::key(null)][$id] ??= 1;
            }
        }

        $completed = [];
        foreach ($released as $root => $parents) {
            $completed[$root] = count(array_filter($cycles[$root] ?? [], fn (array $reads): bool => (new Settlement($reads, []))->completes($parents)));
        }

        return $completed;
    }

    /**
     * @param  array<int, MediaItem>  $items  by id
     * @param  list<int>  $counterOnly  issue counts without a reliable reading order
     */
    public function of(User $user, array $items, array $counterOnly): HistoryFacts
    {
        $isPlayable = fn (MediaItem $item): bool => $this->types->get($item->type)->playable;
        $isRoot = fn (MediaItem $item): bool => $this->types->get($item->type)->isRoot();
        $playable = collect($items)->filter($isPlayable);
        $containers = collect($items)->reject($isPlayable);

        $today = UserCalendar::of($user)->today();
        $leaves = $this->hierarchy->cascadeLeaves($containers->values(), $today);

        // Root context for nested containers (seasons): the season holding
        // the show's "first gap" is in progress even with zero own plays.
        $nestedRootOf = $this->hierarchy->rootIdsByItem(Numbers::ints($containers->reject($isRoot)->pluck('id')));

        $missingRoots = MediaItem::query()
            ->whereIn('id', collect($nestedRootOf)->unique()->reject(fn (int $id) => isset($leaves[$id])))
            ->get();

        $leaves += $this->hierarchy->cascadeLeaves($missingRoots, $today);

        // Roots by id, whether they were asked for or only reached through a
        // season: a season declares no runtime of its own, so the length its
        // episodes fall back to lives up here.
        $roots = $containers->filter($isRoot)->concat($missingRoots)->keyBy(fn (MediaItem $root): int => $root->id);

        $rootOf = $this->rootOf($playable, $containers, $nestedRootOf, $missingRoots, $leaves);
        $activeCycles = $this->cycles->activeForRoots($user, $this->cycleRoots($roots, $playable, $rootOf));

        // A root owns the active cycle; seasons and episodes inherit it.
        $cycleIdOf = [];

        foreach ($rootOf as $itemId => $rootId) {
            $cycleIdOf[$itemId] = ($activeCycles[$rootId] ?? null)?->id;
        }

        $allLeaves = collect(array_merge(...array_values($leaves)));
        [$history, $current, $byCycle] = $this->plays(
            $user,
            [...$playable->map(fn (MediaItem $item): int => $item->id)->values(), ...$allLeaves->map(fn (CascadeLeaf $leaf): int => $leaf->id)],
            $cycleIdOf,
        );

        $series = [];
        foreach ($roots as $root) {
            if ($this->types->hasIssues($root->type)) {
                $series[$root->id] = array_column($leaves[$root->id] ?? [], 'id');
            }
        }

        // A legacy counter settles the base cycle without inventing a dated
        // history entry. An explicit reading or skip takes precedence.
        foreach (UndatedIssueReads::resolved($user, $series, $counterOnly) as $id) {
            $tally = new PlayTally(0, 1);
            $byCycle[WatchCycleResolver::key(null)][$id] ??= $tally;
            if (($cycleIdOf[$id] ?? null) === null) {
                $current[$id] ??= $tally;
            }
        }

        // Drops on container nodes: a skipped season settles its episodes, a
        // dropped show or season shows the drop as its status.
        [$drops, $dropsByCycle] = $this->drops(
            $user,
            $containers->values()->map(fn (MediaItem $item) => $item->id)
                ->merge($allLeaves->map(fn (CascadeLeaf $leaf) => $leaf->parentId))
                ->merge(collect($nestedRootOf)->values())
                ->filter()
                ->unique()
                ->values()
                ->all(),
            $cycleIdOf,
        );

        $itemIds = collect($items)->map(fn (MediaItem $item) => $item->id)->values();

        return new HistoryFacts(
            items: $items,
            leaves: $leaves,
            rootOf: $rootOf,
            roots: $roots->all(),
            cycles: array_map(fn (WatchCycle $cycle): int => $cycle->number, array_filter($activeCycles)),
            history: $history,
            current: $current,
            byCycle: $byCycle,
            drops: $drops,
            dropsByCycle: $dropsByCycle,
            sideTrips: $this->sideTrips($user, $containers->filter($isRoot), $leaves, $activeCycles),
            // Roots ride along even when nobody asked for them: a season met
            // on a list has no show next to it, and the show's open state is
            // what decides whether that season still reads as in progress.
            openStates: MediaUserState::query()
                ->where('user_id', $user->id)
                ->whereIn('media_item_id', $itemIds->concat(array_values($nestedRootOf))->unique())
                ->get(['media_item_id', 'status', 'progress'])
                ->keyBy(fn (MediaUserState $state): int => $state->media_item_id)
                ->all(),
        );
    }

    /**
     * The roots asked for whose cycle under way holds a viewing outside their
     * progression (a special): no counter of theirs moves, but the show is
     * being watched. Read from the user's viewings in the trees, which are
     * few beside the trees themselves.
     *
     * @param  Collection<int, MediaItem>  $roots
     * @param  array<int, list<CascadeLeaf>>  $leaves
     * @param  array<int, WatchCycle|null>  $activeCycles
     * @return array<int, true>
     */
    private function sideTrips(User $user, Collection $roots, array $leaves, array $activeCycles): array
    {
        // A legacy completion on a series or a withdrawn issue can sit
        // outside the reading order. Neither starts a new reading attempt.
        $roots = $roots->filter(fn (MediaItem $root): bool => $this->types->get($root->type)->specialsChildNumber !== null);
        if ($roots->isEmpty()) {
            return [];
        }

        $inProgression = [];

        foreach ($roots as $root) {
            foreach ($leaves[$root->id] ?? [] as $leaf) {
                $inProgression[$leaf->id] = true;
            }
        }

        $cycleOf = [];

        foreach (Play::query()
            ->where('user_id', $user->id)
            ->where('outcome', PlayOutcome::Completed->value)
            ->whereIn('media_item_id', $this->hierarchy->treeIdsQuery(Numbers::ints($roots->pluck('id'))))
            ->distinct()
            ->toBase()
            ->get(['media_item_id', 'watch_cycle_id']) as $row) {
            $itemId = QueryRow::int($row, 'media_item_id');

            if (! isset($inProgression[$itemId])) {
                $cycleOf[$itemId][] = QueryRow::intOrNull($row, 'watch_cycle_id');
            }
        }

        $sideTrips = [];

        foreach ($this->hierarchy->rootIdsByItem(array_keys($cycleOf)) as $itemId => $rootId) {
            if (in_array(($activeCycles[$rootId] ?? null)?->id, $cycleOf[$itemId], true)) {
                $sideTrips[$rootId] = true;
            }
        }

        return $sideTrips;
    }

    /**
     * Every position asked for, every leaf and every leaf's parent, mapped to
     * the root of its hierarchy.
     *
     * @param  Collection<int, MediaItem>  $playable
     * @param  Collection<int, MediaItem>  $containers
     * @param  array<int, int>  $nestedRootOf
     * @param  Collection<int, MediaItem>  $missingRoots
     * @param  array<int, list<CascadeLeaf>>  $leaves
     * @return array<int, int>
     */
    private function rootOf(Collection $playable, Collection $containers, array $nestedRootOf, Collection $missingRoots, array $leaves): array
    {
        $rootOf = $this->hierarchy->rootIdsByItem(Numbers::ints($playable->pluck('id')));

        foreach ($containers as $container) {
            $rootOf[$container->id] = $this->types->get($container->type)->isRoot()
                ? $container->id
                : $nestedRootOf[$container->id];
        }

        foreach ($missingRoots as $root) {
            $rootOf[$root->id] = $root->id;
        }

        foreach ($leaves as $containerId => $containerLeaves) {
            $rootId = $rootOf[$containerId] ?? $containerId;

            foreach ($containerLeaves as $leaf) {
                $rootOf[$leaf->id] = $rootId;

                if ($leaf->parentId !== null) {
                    $rootOf[$leaf->parentId] = $rootId;
                }
            }
        }

        return $rootOf;
    }

    /**
     * The roots whose active cycle decides the positions' counters: the root
     * containers, the playables that are their own root (a film), and the
     * roots of the rest.
     *
     * @param  Collection<int, MediaItem>  $roots
     * @param  Collection<int, MediaItem>  $playable
     * @param  array<int, int>  $rootOf
     * @return Collection<int, MediaItem>
     */
    private function cycleRoots(Collection $roots, Collection $playable, array $rootOf): Collection
    {
        $cycleRoots = $roots->keyBy('id');

        foreach ($playable as $item) {
            if (($rootOf[$item->id] ?? null) === $item->id) {
                $cycleRoots->put($item->id, $item);
            }
        }

        $missing = collect($rootOf)
            ->values()
            ->unique()
            ->reject(fn (int $rootId): bool => $cycleRoots->has($rootId));

        if ($missing->isNotEmpty()) {
            foreach (MediaItem::query()->whereIn('id', $missing)->get() as $root) {
                $cycleRoots->put($root->id, $root);
            }
        }

        return $cycleRoots->values();
    }

    /**
     * One aggregate feeds two views: the totals across the immutable history
     * and the current cycle's slice that progress, gaps and status read.
     *
     * @param  list<int>  $itemIds
     * @param  array<int, int|null>  $cycleIdOf
     * @return array{array<int, PlayTally>, array<int, PlayTally>, array<string, array<int, PlayTally>>}
     */
    private function plays(User $user, array $itemIds, array $cycleIdOf): array
    {
        $completed = "outcome = '".PlayOutcome::Completed->value."'";
        $dropped = "outcome = '".PlayOutcome::Dropped->value."'";
        $order = Play::orderKeySql();

        $rows = Play::query()->onCalendar(UserCalendar::of($user))
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', $itemIds)
            ->selectRaw(implode(', ', [
                'media_item_id',
                'watch_cycle_id',
                'count(*) as entry_count',
                "sum(case when {$completed} then 1 else 0 end) as play_count",
                // The newest entry's own moment: a day without its hour reads as its
                // start, before an hour of that day the entry is newer than.
                Play::ofNewestSql($completed, 'calendar_at').' as last_watched_at',
                Play::ofNewestSql($dropped, 'calendar_at').' as last_dropped_at',
                // Sortable (watched_at, id) key per outcome so "which entry is
                // latest" tiebreaks on creation order, not a bare timestamp —
                // a completion sharing an explicit date with a drop must win.
                "max(case when {$completed} then {$order} end) as last_watched_key",
                "max(case when {$dropped} then {$order} end) as last_dropped_key",
                // The frozen hours are the last attempt's, not the largest of every attempt.
                'cast('.Play::ofNewestSql($dropped, 'amount').' as integer) as dropped_amount',
                'sum(amount) as total_amount',
            ]))
            ->groupBy('media_item_id', 'watch_cycle_id')
            ->toBase()
            ->get();

        $byItem = [];
        $current = [];
        $byCycle = [];

        foreach ($rows as $row) {
            $itemId = QueryRow::int($row, 'media_item_id');
            $cycleId = QueryRow::intOrNull($row, 'watch_cycle_id');
            $tally = PlayTally::fromRow($row);

            $byItem[$itemId][] = $tally;
            $byCycle[WatchCycleResolver::key($cycleId)][$itemId] = $tally;

            if ($cycleId === ($cycleIdOf[$itemId] ?? null)) {
                $current[$itemId] = $tally;
            }
        }

        return [array_map(PlayTally::merge(...), $byItem), $current, $byCycle];
    }

    /**
     * The containers standing dropped in the cycle they are in now, each with
     * when that was (null when nobody knows), and in every cycle by key.
     *
     * @param  array<int, int>  $containerIds
     * @param  array<int, int|null>  $cycleIdOf
     * @return array{array<int, string|null>, array<string, array<int, true>>}
     */
    private function drops(User $user, array $containerIds, array $cycleIdOf): array
    {
        $order = Play::orderKeySql();
        $rows = Play::query()->onCalendar(UserCalendar::of($user))
            ->where('user_id', $user->id)
            ->forCurrentAttempt()
            ->whereIn('media_item_id', $containerIds)
            // A volume could have several dated attempts before it had children.
            // Compare time and id just as Play::newestFirst does.
            ->groupBy('media_item_id', 'watch_cycle_id')
            ->selectRaw('media_item_id, watch_cycle_id, max(calendar_at) as dropped_at')
            ->havingRaw("max(case when outcome = ? then {$order} end) = max({$order})", [PlayOutcome::Dropped->value])
            ->toBase()
            ->get();

        $drops = [];
        $byCycle = [];

        foreach ($rows as $row) {
            $itemId = QueryRow::int($row, 'media_item_id');
            $cycleId = QueryRow::intOrNull($row, 'watch_cycle_id');
            $byCycle[WatchCycleResolver::key($cycleId)][$itemId] = true;

            if (($cycleIdOf[$itemId] ?? null) === $cycleId) {
                $drops[$itemId] = QueryRow::textOrNull($row, 'dropped_at');
            }
        }

        return [$drops, $byCycle];
    }
}
