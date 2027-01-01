<?php

namespace App\Users\Statistics\Data;

use App\Enums\PlayOutcome;
use App\Library\Data\EntryCost;
use Carbon\CarbonImmutable;

/** One history entry as the statistics read it: what, under which title, when (the user's clock) and at what cost. */
final readonly class HistoryEntry
{
    public function __construct(
        public int $itemId,
        public string $itemType,
        /** The title the library files the entry under (a show for an episode). */
        public int $rootId,
        public string $rootType,
        public PlayOutcome $outcome,
        /** Something finished: a completed entry of a type that is played (see UserHistory). */
        public bool $completed,
        /** Whether it makes its title one of the period's (see UserHistory). */
        public bool $countsTitle,
        /** A series mark kept as history when reading moved to individual issues. */
        public bool $priorReading,
        /** Null when it cost nothing countable. */
        public ?EntryCost $cost,
        /** On the user's clock; null when nobody knows when it was. */
        public ?CarbonImmutable $at,
        /** Y-m-d of `$at`. */
        public ?string $day,
        /** The hour of `$at`; null too when only the day is known. */
        public ?int $hour,
    ) {}

    /** The minutes it took as logged, watched or played; nothing for an entry counted in a unit that is read. */
    public function loggedMinutes(): int
    {
        return $this->cost?->loggedMinutes() ?? 0;
    }
}
