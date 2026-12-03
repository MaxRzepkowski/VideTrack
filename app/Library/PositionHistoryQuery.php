<?php

namespace App\Library;

use App\Catalog\Hierarchy;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * A user's entries on a position and everything under it, newest first: a
 * show's history is mostly its episodes', since watching a show logs plays
 * on the episodes and only a drop on the show itself.
 */
final readonly class PositionHistoryQuery
{
    public function __construct(private Hierarchy $hierarchy) {}

    /**
     * @return Builder<Play>
     */
    public function of(User $user, MediaItem $item): Builder
    {
        return Play::query()
            ->where('user_id', $user->id)
            // A subquery, not a list of ids: a long-running show has thousands of episodes.
            ->whereIn('media_item_id', $this->hierarchy->treeIdsQuery([$item->id]))
            ->with(['watchCycle:id,number', 'mediaItem.parent.parent'])
            ->newestFirst();
    }
}
