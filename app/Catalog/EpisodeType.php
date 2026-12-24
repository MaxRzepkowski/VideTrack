<?php

namespace App\Catalog;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the provider says an episode is within its season: an ordinary one,
 * the season's finale or a mid-season finale. Unknown when the provider says
 * nothing (or the row carries none): the season's last known episode is
 * then taken for its finale.
 */
#[TypeScript]
enum EpisodeType: string
{
    case Standard = 'standard';
    case Finale = 'finale';
    case MidSeason = 'mid_season';

    /**
     * Whether an episode ends its season: the provider calls it the finale,
     * or calls it nothing and it is the last one known. An ordinary episode
     * ends nothing, however new: its season is still running.
     */
    public static function closesSeason(?self $type, bool $lastKnown): bool
    {
        return $type === self::Finale || ($type === null && $lastKnown);
    }
}
