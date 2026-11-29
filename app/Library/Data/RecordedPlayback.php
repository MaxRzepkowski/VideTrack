<?php

namespace App\Library\Data;

/**
 * What recording a report came to: the stops it made count, and the row
 * of its own stop while that may still count (a later report of the next
 * episode can make it).
 */
final readonly class RecordedPlayback
{
    /** @param  list<CountedStop>  $counted */
    public function __construct(
        public array $counted = [],
        public ?int $openStop = null,
    ) {}
}
