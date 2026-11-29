<?php

namespace App\Library\Data;

use App\Library\Playback;
use Carbon\CarbonImmutable;

/** Where a playback short of watched stopped, how far it got, and the moment its viewing carries should it count. */
final readonly class ShortStop
{
    public function __construct(
        public CarbonImmutable $at,
        public Playback $playback,
        public CarbonImmutable $countsAt,
    ) {}
}
