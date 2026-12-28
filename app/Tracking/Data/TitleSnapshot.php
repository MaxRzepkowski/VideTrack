<?php

namespace App\Tracking\Data;

use App\Catalog\DatePrecision;
use App\Tracking\EpisodeMoves;

/** A root as it stood before a refresh: what a refresh may change that users are told about. */
final readonly class TitleSnapshot
{
    /**
     * @param  array<string, array{date: string, precision: DatePrecision}>|null  $related  the first date of each of a game's DLC, remakes and remasters, by ref; null when its provider never listed them
     * @param  EpisodeWindow|null  $episodes  the coming episodes ({@see EpisodeMoves::window()}); null for a title without episodes
     */
    public function __construct(
        /** The name a notification's card shows, and the language it was read in: null for the row's own name. */
        public string $title,
        public ?string $titleLanguage,
        public ?string $releaseDate,
        public DatePrecision $releaseDatePrecision,
        public ?string $status,
        /** @var list<int> regular seasons, highest number first */
        public array $seasons,
        public ?array $related,
        public ?EpisodeWindow $episodes,
    ) {}
}
