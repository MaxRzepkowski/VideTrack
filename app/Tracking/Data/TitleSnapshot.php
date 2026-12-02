<?php

namespace App\Tracking\Data;

use App\Catalog\DatePrecision;

/** A root as it stood before a refresh: what a refresh may change that users are told about. */
final readonly class TitleSnapshot
{
    /**
     * @param  array<string, array{date: string, precision: DatePrecision}>|null  $related  the first date of each of a game's DLC, remakes and remasters, by ref; null when its provider never listed them
     */
    public function __construct(
        public ?string $releaseDate,
        public DatePrecision $releaseDatePrecision,
        public ?string $status,
        public ?int $maxSeason,
        public ?array $related,
    ) {}
}
