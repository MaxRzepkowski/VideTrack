<?php

namespace App\Catalog\Providers\Tmdb;

use App\Catalog\EpisodeBadge;
use App\Catalog\EpisodeType;
use App\Support\Payload;

/** An episode's badge, its place in the show read off TMDB's numbering: seasons from 1, the specials in season 0. */
final readonly class TmdbEpisodeBadges
{
    public static function of(?EpisodeType $type, int $season, bool $opensSeason, bool $closesEndedShow): ?EpisodeBadge
    {
        return EpisodeBadge::of(
            $type,
            specials: $season === 0,
            opensSeason: $opensSeason,
            inFirstSeason: $season === 1,
            inLastSeasonOfEndedShow: $closesEndedShow,
        );
    }

    /**
     * Whether an episode opens its season, told without the season's list. A
     * saga season numbered on from the one before (some anime) opens right
     * after the episodes of the earlier seasons, specials aside, and runs past
     * its own count, which a season numbered from one never does.
     *
     * @param  array<array-key, mixed>  $show  the tv details payload
     */
    public static function opensSeason(array $show, int $season, int $number): bool
    {
        if ($number === 1) {
            return true;
        }

        $before = 0;
        $own = null;

        foreach (Payload::list($show['seasons'] ?? null) as $entry) {
            $at = Payload::int($entry, 'season_number');
            $count = Payload::int($entry, 'episode_count') ?? 0;

            if ($at === $season) {
                $own = $count;
            } elseif ($at !== null && $at > 0 && $at < $season) {
                $before += $count;
            }
        }

        return $own !== null && $number > $own && $number === $before + 1;
    }
}
