<?php

namespace App\Library\Data;

use App\Catalog\ProgressUnit;

/** What one history entry cost: minutes watched, or an amount of its type's own unit. */
final readonly class EntryCost
{
    /** How a day's totals name time watched, apart from time played (`minutes`). */
    private const WATCHED = 'watch';

    public function __construct(
        /** Null for a viewing, counted in minutes. */
        public ?ProgressUnit $unit,
        public int $amount,
    ) {}

    /** The total of a day it adds up in: watching, or its unit. */
    public function bucket(): string
    {
        return $this->unit->value ?? self::WATCHED;
    }

    /** The minutes logged, watched or played; none for what is read, whose time can only be estimated. */
    public function loggedMinutes(): int
    {
        return $this->unit?->isRead() === true ? 0 : $this->amount;
    }
}
