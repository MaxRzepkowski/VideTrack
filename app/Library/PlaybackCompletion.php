<?php

namespace App\Library;

/**
 * When a playback that stopped counts as watched. A media server reports a
 * stop, not a verdict: credits, a skipped outro or simply closing the app
 * all arrive the same way, so a stop past the threshold is a finished
 * viewing, a stop before it is not.
 */
final class PlaybackCompletion
{
    private const PERCENT = 100;

    /** The share of the runtime, in percent, a stop has to reach. */
    public static function threshold(): int
    {
        return config()->integer('tracker.scrobble.completion_threshold');
    }

    public static function finished(Playback $playback): bool
    {
        return $playback->share >= self::threshold();
    }

    /**
     * How far in a stop at $position of a playback $length long got, in
     * percent to two places: a webhook and an import weigh one stop alike.
     */
    public static function shareAt(int $position, int $length): float
    {
        return $length > 0 ? min((float) self::PERCENT, round($position / $length * self::PERCENT, 2)) : 0.0;
    }
}
