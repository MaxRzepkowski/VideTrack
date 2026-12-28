<?php

namespace App\Catalog;

use App\Models\MediaItem;

/** An air date alone cannot tell apart episodes released together. */
final class EpisodeMatch
{
    /** @param list<MediaItem> $episodes */
    public static function unique(MediaItem $old, array $episodes): ?MediaItem
    {
        if ($old->release_date === null || $old->release_date_precision !== DatePrecision::Day) {
            return null;
        }

        $pair = null;
        foreach ($episodes as $episode) {
            if ($episode->release_date_precision !== DatePrecision::Day
                || ! $episode->release_date?->isSameDay($old->release_date)
                || ! self::sameContent($old, $episode)) {
                continue;
            }

            if ($pair !== null) {
                return null;
            }

            $pair = $episode;
        }

        return $pair;
    }

    private static function sameContent(MediaItem $old, MediaItem $episode): bool
    {
        if (self::generic($old->title) || self::generic($episode->title)) {
            return $old->runtime !== null && $old->runtime > 0 && $old->runtime === $episode->runtime;
        }

        return Matching::sameTitle($old->title, $episode->title);
    }

    private static function generic(string $title): bool
    {
        return preg_match('/^(?:episode|odcinek)\s+\d+$/iu', trim($title)) === 1;
    }
}
