<?php

namespace App\Catalog;

use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\PartBranch;
use App\Models\MediaItem;

/** An air date alone cannot tell apart episodes released together. */
final class EpisodeMatch
{
    /**
     * A replacement must be unique in both directions. Two missing
     * episodes competing for one special are just as ambiguous as a
     * single missing episode with two possible destinations.
     *
     * @param  list<MediaItem>  $missing
     * @param  array<string, PartBranch>  $incoming
     * @param  list<MediaItem>  $unlisted  active children retained after an empty answer
     * @return array<string, MediaItem> original rows by incoming position
     */
    public static function replacements(array $missing, array $incoming, array $unlisted): array
    {
        $before = $after = [];
        foreach ($missing as $item) {
            if ($item->type === 'episode' && ($day = self::day($item)) !== null) {
                $before[$day][] = $item;
            }
        }
        if ($before === []) {
            return [];
        }

        foreach ($incoming as $branch) {
            $episode = $branch->summary;
            if ($episode->type === 'episode' && ($day = self::day($episode)) !== null && isset($before[$day])) {
                $after[$day][] = $episode;
            }
        }

        // A season returning no data cannot break a tie. Its remembered
        // episodes still count, but only a fresh listing can be a destination.
        foreach ($unlisted as $item) {
            if ($item->type === 'episode' && ($day = self::day($item)) !== null && isset($after[$day])) {
                $after[$day][] = $item;
            }
        }

        $pairs = [];
        foreach ($after as $day => $episodes) {
            foreach ($before[$day] as $old) {
                $new = self::unique($old, $episodes);
                if ($new instanceof MediaSummary && self::unique($new, $before[$day]) === $old) {
                    $pairs[$new->key()] = $old;
                }
            }
        }

        return $pairs;
    }

    /**
     * @template T of MediaItem|MediaSummary
     *
     * @param  list<T>  $episodes
     * @return T|null
     */
    public static function unique(MediaItem|MediaSummary $old, array $episodes): MediaItem|MediaSummary|null
    {
        $day = self::day($old);
        if ($day === null) {
            return null;
        }

        $pair = null;
        foreach ($episodes as $episode) {
            if (self::day($episode) !== $day || ! self::sameContent($old, $episode)) {
                continue;
            }

            if ($pair !== null) {
                return null;
            }

            $pair = $episode;
        }

        return $pair;
    }

    private static function day(MediaItem|MediaSummary $episode): ?string
    {
        if ($episode instanceof MediaSummary) {
            return $episode->releasePrecision === DatePrecision::Day ? $episode->releaseDate : null;
        }

        return $episode->release_date_precision === DatePrecision::Day ? $episode->release_date?->toDateString() : null;
    }

    private static function sameContent(MediaItem|MediaSummary $old, MediaItem|MediaSummary $episode): bool
    {
        if (self::generic($old->title) || self::generic($episode->title)) {
            return $old->runtime !== null && $old->runtime > 0 && $old->runtime === $episode->runtime;
        }

        return Matching::samePartTitle($old->title, $episode->title);
    }

    private static function generic(string $title): bool
    {
        return preg_match('/^(?:episode|odcinek)\s+\d+$/iu', trim($title)) === 1;
    }
}
