<?php

namespace App\Integrations\Import\Data;

use App\Library\PlayDating;
use Carbon\CarbonImmutable;

/**
 * An abandoned attempt, with the counter sunk into it. Its date is when it was
 * given up, unless $dating says it is only when the source was told.
 */
final readonly class ImportDrop
{
    public function __construct(
        public ?CarbonImmutable $at = null,
        public ?int $amount = null,
        public PlayDating $dating = PlayDating::Viewing,
    ) {}

    /** Given up at $at where the source says when, else only listed there by $listedAt ({@see PlayDating::Listed}). */
    public static function onDateOrListed(?CarbonImmutable $at, ?CarbonImmutable $listedAt, ?int $amount = null): self
    {
        return $at === null ? new self($listedAt, $amount, PlayDating::Listed) : new self($at, $amount);
    }
}
