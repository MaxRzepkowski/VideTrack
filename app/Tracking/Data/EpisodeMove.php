<?php

namespace App\Tracking\Data;

use App\Models\MediaItem;

/** An episode whose air date moved, or which lost it: the row as it stands now (its parent loaded) and the day it had. */
final readonly class EpisodeMove
{
    public function __construct(
        public MediaItem $episode,
        public string $oldDate,
    ) {}

    /** The day it airs now; null when it was pulled from the schedule. */
    public function newDate(): ?string
    {
        return $this->episode->release_date?->toDateString();
    }
}
