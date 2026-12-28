<?php

namespace App\Library\Data;

use App\Library\Playback;
use App\Library\PlaybackReports;
use App\Library\PlaybackState;
use Carbon\CarbonImmutable;

/**
 * What one report says of an episode's playback, as the rule of the next
 * episode weighs it ({@see PlaybackReports}): when it is known
 * to have played, and for a stop short of watched, where and how far.
 */
final readonly class ReportedPlayback
{
    private function __construct(
        public PlaybackState $state,
        /** The earliest moment it is known to have played; null when the report says only where it ended. */
        public ?CarbonImmutable $began,
        /** Set for a stop short of watched, and only for one. */
        public ?ShortStop $stop = null,
        /** The end of the viewing, when the source can date it. */
        public ?CarbonImmutable $finishedAt = null,
    ) {}

    public static function playing(CarbonImmutable $at): self
    {
        return new self(PlaybackState::Playing, $at);
    }

    public static function finished(?CarbonImmutable $began, ?CarbonImmutable $finishedAt): self
    {
        return new self(PlaybackState::Finished, $began, finishedAt: $finishedAt);
    }

    public static function stoppedShort(?CarbonImmutable $began, CarbonImmutable $stoppedAt, Playback $playback, CarbonImmutable $countsAt): self
    {
        return new self(PlaybackState::StoppedShort, $began, new ShortStop($stoppedAt, $playback, $countsAt));
    }
}
