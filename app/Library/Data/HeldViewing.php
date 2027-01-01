<?php

namespace App\Library\Data;

use App\Library\BackfillOutcome;
use App\Models\Play;

/** The viewing the library holds already for one reported from outside, and how the two compare. */
final readonly class HeldViewing
{
    public function __construct(
        public Play $play,
        public BackfillOutcome $outcome,
    ) {}
}
