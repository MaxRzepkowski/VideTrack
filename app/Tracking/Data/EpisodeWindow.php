<?php

namespace App\Tracking\Data;

/** A show's coming episodes as they stood before a refresh, and the ones an earlier refresh found without a date. */
final readonly class EpisodeWindow
{
    /**
     * @param  array<int, string>  $days  the coming episodes' air days, by row id, the earliest first
     * @param  array<int, array{date: string, seen: int}>  $undated  by row id: the day each had, and when (a Unix time) it was first found without one
     */
    public function __construct(
        public array $days,
        public array $undated,
    ) {}
}
