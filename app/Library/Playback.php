<?php

namespace App\Library;

/**
 * How far one stopped playback got: its share of the runtime, and, when
 * the length behind that share is known, the time it had still to go.
 * What that makes of it is {@see PlaybackCompletion}'s to say.
 */
final readonly class Playback
{
    private const PERCENT = 100;

    private function __construct(
        /** 0–100, to two places. */
        public float $share,
        public ?int $remainingSeconds,
    ) {}

    /**
     * A stop at $position of a playback $length long, both counted in units
     * of which $unitsPerSecond make a second (a server's milliseconds or
     * ticks): the share is weighed in the units the server sent.
     */
    public static function at(int $position, int $length, int $unitsPerSecond = 1): self
    {
        return new self(
            PlaybackCompletion::shareAt($position, $length),
            $length > 0 ? intdiv(max(0, $length - $position), $unitsPerSecond) : null,
        );
    }

    /** A stop known only by its share; the time left follows from a length when one is known. */
    public static function ofShare(float $percent, ?int $lengthSeconds): self
    {
        $share = max(0.0, min((float) self::PERCENT, $percent));

        return new self(
            $share,
            $lengthSeconds !== null && $lengthSeconds > 0 ? (int) round($lengthSeconds * (self::PERCENT - $share) / self::PERCENT) : null,
        );
    }
}
