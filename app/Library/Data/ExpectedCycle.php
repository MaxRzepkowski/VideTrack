<?php

namespace App\Library\Data;

use App\Exceptions\WatchCycleChanged;
use App\Models\WatchCycle;

/** The cycle confirmed by the caller. A number alone cannot distinguish a cancelled run from its replacement. */
final readonly class ExpectedCycle
{
    public function __construct(public int $number, public ?int $id = null) {}

    public function verify(?WatchCycle $active): void
    {
        if (($active->number ?? 1) !== $this->number || ($this->id !== null && $active?->id !== $this->id)) {
            throw new WatchCycleChanged('The confirmed cycle is no longer active.');
        }
    }
}
