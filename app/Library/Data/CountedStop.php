<?php

namespace App\Library\Data;

use App\Models\MediaItem;
use Carbon\CarbonImmutable;

/** An episode stopped short of watched that counts now the next one is seen to have started, and when. */
final readonly class CountedStop
{
    public function __construct(
        public MediaItem $episode,
        public CarbonImmutable $at,
    ) {}
}
