<?php

namespace App\Catalog;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What an episode opens or closes in its show: the chip its card carries. */
#[TypeScript]
enum EpisodeBadge: string
{
    case SeriesPremiere = 'series_premiere';
    case SeasonPremiere = 'season_premiere';
    case MidSeasonFinale = 'mid_season_finale';
    case SeriesFinale = 'series_finale';
    case SeasonFinale = 'season_finale';

    /**
     * The badge of one episode, from its type and its place in the show. The
     * episode opening a season premieres it, and the first season's premieres
     * the series; specials stand outside the run and open nothing. Then its type
     * names a break, and what closes the season ({@see EpisodeType::closesSeason()})
     * is its finale, or the series' in the last season of an ended show.
     *
     * @param  bool  $lastKnown  the last episode known of its season; left out where only the provider's own word counts
     */
    public static function of(?EpisodeType $type, bool $specials, bool $opensSeason, bool $inFirstSeason, bool $inLastSeasonOfEndedShow, bool $lastKnown = false): ?self
    {
        $closesSeason = EpisodeType::closesSeason($type, $lastKnown);

        return match (true) {
            ! $specials && $opensSeason && $inFirstSeason => self::SeriesPremiere,
            ! $specials && $opensSeason => self::SeasonPremiere,
            $type === EpisodeType::MidSeason => self::MidSeasonFinale,
            $closesSeason && $inLastSeasonOfEndedShow => self::SeriesFinale,
            $closesSeason => self::SeasonFinale,
            default => null,
        };
    }

    /** The episode opens its season; the first season's opener premieres the series too. */
    public function isPremiere(): bool
    {
        return $this === self::SeriesPremiere || $this === self::SeasonPremiere;
    }

    /** The episode closes a run of the show: a season, its first half, or the series. */
    public function isFinale(): bool
    {
        return $this === self::MidSeasonFinale || $this === self::SeasonFinale || $this === self::SeriesFinale;
    }

    public function label(?string $locale = null): string
    {
        return match ($this) {
            self::SeriesPremiere => __('common.series_premiere', [], $locale),
            self::SeasonPremiere => __('common.season_premiere', [], $locale),
            self::MidSeasonFinale => __('common.mid_season_finale', [], $locale),
            self::SeasonFinale => __('common.season_finale', [], $locale),
            self::SeriesFinale => __('common.series_finale', [], $locale),
        };
    }
}
