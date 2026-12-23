<?php

namespace App\Users;

use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaItemSummaries;
use App\Models\Favorite;
use App\Models\User;

/** The newest favorites a profile opens with; the favorites panel has the rest. */
final readonly class FavoritesShelf
{
    /** One row of the shelf grid at its widest, so no lone card spills onto a second one. */
    public const SHOWN = 5;

    public function __construct(private MediaItemSummaries $cards) {}

    /**
     * @return list<MediaSummary>
     */
    public function of(User $user): array
    {
        return array_values($user->favorites()
            ->with('mediaItem.parent.parent')
            ->latest('created_at')
            ->limit(self::SHOWN)
            ->get()
            ->map(fn (Favorite $favorite): MediaSummary => $this->cards->inContext($favorite->mediaItem))
            ->all());
    }
}
