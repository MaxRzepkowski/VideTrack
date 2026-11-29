<?php

use App\Library\Playback;
use App\Library\PlaybackCompletion;

test('a playback counts from the completion threshold of its length on', function () {
    $length = 100 * 60;
    $atThreshold = intdiv($length * PlaybackCompletion::threshold(), 100);

    expect(PlaybackCompletion::finished(Playback::at($atThreshold, $length)))->toBeTrue()
        ->and(PlaybackCompletion::finished(Playback::at($atThreshold - 1, $length)))->toBeFalse()
        ->and(Playback::at($atThreshold, $length)->share)->toBe((float) PlaybackCompletion::threshold());
});

test('a length of nothing is covered by no playback and leaves no time to tell', function () {
    $playback = Playback::at(10_000, 0);

    expect(PlaybackCompletion::finished($playback))->toBeFalse()
        ->and($playback->share)->toBe(0.0)
        ->and($playback->remainingSeconds)->toBeNull();
});

test('the threshold is the one set for incoming scrobbles', function () {
    config(['tracker.scrobble.completion_threshold' => 90]);

    expect(PlaybackCompletion::finished(Playback::ofShare(89.9, null)))->toBeFalse()
        ->and(PlaybackCompletion::finished(Playback::ofShare(90.0, null)))->toBeTrue();
});

test('a stop counts from the threshold of the playback\'s own length on, to two places', function () {
    $length = 2_400_000;
    $atThreshold = intdiv($length * PlaybackCompletion::threshold(), 100);
    // A hundredth of a percent short.
    $short = $atThreshold - intdiv($length, 10_000);

    expect(PlaybackCompletion::finished(Playback::at($atThreshold, $length, 1000)))->toBeTrue()
        // A millisecond short rounds to the threshold, as a webhook's stop does.
        ->and(PlaybackCompletion::finished(Playback::at($atThreshold - 1, $length, 1000)))->toBeTrue()
        ->and(PlaybackCompletion::finished(Playback::at($short, $length, 1000)))->toBeFalse();
});

test('a stop\'s share is in percent to two places, and a position past the end is all of it', function () {
    expect(PlaybackCompletion::shareAt(1, 3))->toBe(33.33)
        ->and(PlaybackCompletion::shareAt(5, 4))->toBe(100.0)
        ->and(PlaybackCompletion::shareAt(5, 0))->toBe(0.0);
});

test('the time left is counted in seconds of the units the length was sent in', function () {
    expect(Playback::at(1_523_500, 1_798_176, 1000)->remainingSeconds)->toBe(274)
        ->and(Playback::at(5, 4)->remainingSeconds)->toBe(0);
});

test('a share alone leaves the time to go unknown unless a length is given, and stays within the whole', function () {
    expect(Playback::ofShare(80.0, null)->remainingSeconds)->toBeNull()
        ->and(Playback::ofShare(80.0, 1200)->remainingSeconds)->toBe(240)
        ->and(Playback::ofShare(120.0, 1200)->share)->toBe(100.0)
        ->and(Playback::ofShare(120.0, 1200)->remainingSeconds)->toBe(0);
});
