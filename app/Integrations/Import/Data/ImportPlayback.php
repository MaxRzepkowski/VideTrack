<?php

namespace App\Integrations\Import\Data;

use App\Integrations\Import\PlaybackStop;
use Carbon\CarbonImmutable;

/**
 * A playback a source reports by how far it got rather than as a viewing:
 * a media server's log (how long it ran), a player's saved position.
 * Whether it stands as one is weighed once the title is placed, by its own
 * length or else the runtime the catalog has.
 */
final readonly class ImportPlayback
{
    public function __construct(
        /** How far in it got, or how long it ran, in units of which $unitsPerSecond make a second. */
        public int $position,
        /** Its own length in the same units; null for the title's runtime in the catalog. */
        public ?int $length,
        /** When it began and stopped; null for a log line whose time could not be read. */
        public ?CarbonImmutable $began,
        public ?CarbonImmutable $stoppedAt,
        public PlaybackStop $stop,
        public int $unitsPerSecond = 1,
    ) {}
}
