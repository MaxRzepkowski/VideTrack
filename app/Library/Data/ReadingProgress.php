<?php

namespace App\Library\Data;

/** The same gap and counters drive the series page, reading shelf and its actions. */
final readonly class ReadingProgress
{
    public function __construct(
        public int $read,
        public ?int $available,
        public ?EpisodePointer $next = null,
        public int $skipped = 0,
        public ?int $position = null,
        public ?int $nextId = null,
        public ?int $completedCycles = null,
    ) {}

    public function remaining(): ?int
    {
        return $this->available === null ? null : $this->available - $this->read - $this->skipped;
    }

    public function withCompletedCycles(int $completed): self
    {
        return clone($this, ['completedCycles' => $completed]);
    }
}
