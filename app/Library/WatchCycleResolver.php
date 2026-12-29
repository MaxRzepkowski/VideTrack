<?php

namespace App\Library;

use App\Library\Data\ExpectedCycle;
use App\Models\MediaItem;
use App\Models\User;
use App\Models\WatchCycle;
use Illuminate\Support\Collection;

final readonly class WatchCycleResolver
{
    /** How plays group by cycle: null is the implicit first one. */
    public static function key(?int $cycleId): string
    {
        return $cycleId === null ? 'base' : "cycle:{$cycleId}";
    }

    /**
     * The same answer as {@see activeFor()} inside a query: the active cycle's
     * id of the root in `$rootColumn` for the user in `$userColumn`, 0 for the
     * implicit first one (compare it against `coalesce(watch_cycle_id, 0)`).
     * Both columns are the caller's own SQL, never input.
     *
     * @param  literal-string  $userColumn
     * @param  literal-string  $rootColumn
     * @return literal-string
     */
    public static function activeCycleSql(string $userColumn, string $rootColumn): string
    {
        return 'coalesce((select active_cycles.id from watch_cycles as active_cycles '
            ."where active_cycles.user_id = {$userColumn} and active_cycles.media_item_id = {$rootColumn} "
            .'order by active_cycles.number desc limit 1), 0)';
    }

    /**
     * The latest explicit cycle for a root. Null represents the implicit
     * initial cycle.
     */
    public function activeFor(User $user, MediaItem $root, ?ExpectedCycle $expected = null): ?WatchCycle
    {
        $active = WatchCycle::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $root->id)
            ->orderByDesc('number')
            ->first();

        $expected?->verify($active);

        return $active;
    }

    /**
     * Resolve active cycles for several roots with one query. Every supplied
     * root gets an entry; null means its implicit initial cycle is active.
     *
     * @param  Collection<int, MediaItem>  $roots
     * @return array<int, WatchCycle|null>
     */
    public function activeForRoots(User $user, Collection $roots): array
    {
        $active = array_fill_keys($roots->map(fn (MediaItem $root): int => $root->id)->all(), null);

        if ($active === []) {
            return [];
        }

        foreach (WatchCycle::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', array_keys($active))
            ->orderByDesc('number')
            ->get() as $cycle) {
            $active[$cycle->media_item_id] ??= $cycle;
        }

        return $active;
    }
}
