<?php

namespace App\Library;

/**
 * When a playback that stopped counts as watched. A media server reports a
 * stop, not a verdict: credits, a skipped outro or simply closing the app
 * all arrive the same way, so a stop past the threshold is a finished
 * viewing, and so is one in its last minutes, where the credits run, once
 * past a floor that keeps a short film stopped halfway from counting. An
 * episode stopped short of that counts too once the next one starts soon
 * after ({@see PlaybackReports}), if it got far enough in for moving on
 * to mean the credits rather than giving up.
 */
final class PlaybackCompletion
{
    private const PERCENT = 100;

    private const SECONDS_PER_MINUTE = 60;

    /** The share of the runtime, in percent, a stop has to reach. */
    public static function threshold(): int
    {
        return config()->integer('tracker.scrobble.completion_threshold');
    }

    public static function finished(Playback $playback): bool
    {
        return $playback->share >= self::threshold() || self::inCredits($playback);
    }

    /** Whether an episode stopped here counts once the next one starts soon after. */
    public static function countsIfNextFollows(Playback $playback): bool
    {
        return $playback->share >= config()->integer('tracker.scrobble.next_episode_floor');
    }

    /** How soon after a stop the next episode has to start, either way of it: a report's moments are a player's estimates. */
    public static function nextEpisodeMinutes(): int
    {
        return config()->integer('tracker.scrobble.next_episode_minutes');
    }

    /** Whether it stopped within the minutes credits run, far enough in for that to mean the end. */
    private static function inCredits(Playback $playback): bool
    {
        return $playback->remainingSeconds !== null
            && $playback->remainingSeconds <= config()->integer('tracker.scrobble.credits_minutes') * self::SECONDS_PER_MINUTE
            && $playback->share >= config()->integer('tracker.scrobble.credits_floor');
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
