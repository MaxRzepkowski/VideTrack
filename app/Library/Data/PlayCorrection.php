<?php

namespace App\Library\Data;

use App\Library\WatchedAt;

/** What to put right about one history entry. What is left out stays as it is. */
final readonly class PlayCorrection
{
    /**
     * @param  int|null  $amount  what the attempt cost, in the type's progress unit; null clears it
     */
    private function __construct(
        public bool $correctsAmount,
        public ?int $amount,
        public ?WatchedAt $watchedAt,
    ) {}

    public static function amount(?int $amount): self
    {
        return new self(true, $amount, null);
    }

    public static function date(WatchedAt $watchedAt): self
    {
        return new self(false, null, $watchedAt);
    }

    public function andDate(WatchedAt $watchedAt): self
    {
        return new self($this->correctsAmount, $this->amount, $watchedAt);
    }
}
