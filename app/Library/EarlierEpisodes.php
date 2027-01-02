<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Data\CascadeLeaf;
use App\Catalog\Hierarchy;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The aired episodes before the one a user starts logging a stored show at.
 * As with the issues of a comic, only the first entry asks about them: once
 * the show has any history, a gap in it was left by someone who knows it.
 */
final readonly class EarlierEpisodes
{
    public function __construct(
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
    ) {}

    /** @return list<CascadeLeaf> in hierarchy order; none for a special, which no progression leads to */
    public function before(User $user, MediaItem $episode, MediaItem $show): array
    {
        if ($this->cycles->activeFor($user, $show) !== null
            || Play::query()->where('user_id', $user->id)->whereIn('media_item_id', $this->hierarchy->treeIdsQuery([$show->id]))->exists()) {
            return [];
        }

        $leaves = $this->hierarchy->cascadeLeaves(new Collection([$show]), UserCalendar::of($user)->today())[$show->id] ?? [];

        return CascadeLeaf::airedBefore($leaves, $episode->provider_ref);
    }
}
