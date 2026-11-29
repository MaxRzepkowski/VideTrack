<?php

use App\Library\PlaybackCompletion;

test('a playback counts from the completion threshold of the runtime on', function () {
    $runtime = 100;
    $threshold = PlaybackCompletion::threshold();
    $atThreshold = intdiv($runtime * 60 * $threshold, 100);

    expect(PlaybackCompletion::covers($atThreshold, $runtime))->toBeTrue()
        ->and(PlaybackCompletion::covers($atThreshold - 1, $runtime))->toBeFalse()
        ->and(PlaybackCompletion::share($atThreshold, $runtime))->toBe((float) $threshold);
});

test('a runtime of nothing is covered by no playback', function () {
    expect(PlaybackCompletion::covers(10_000, 0))->toBeFalse()
        ->and(PlaybackCompletion::share(10_000, 0))->toBe(0.0);
});

test('the threshold is the one set for incoming scrobbles', function () {
    config(['tracker.scrobble.completion_threshold' => 90]);

    expect(PlaybackCompletion::reached(89.9))->toBeFalse()
        ->and(PlaybackCompletion::reached(90.0))->toBeTrue();
});

test('a stop counts from the threshold of the playback\'s own length on, to two places, and a length of nothing never does', function () {
    $length = 2_400_000;
    $atThreshold = intdiv($length * PlaybackCompletion::threshold(), 100);
    // A hundredth of a percent short.
    $short = $atThreshold - intdiv($length, 10_000);

    expect(PlaybackCompletion::reachedAt($atThreshold, $length))->toBeTrue()
        // A millisecond short rounds to the threshold, as a webhook's stop does.
        ->and(PlaybackCompletion::reachedAt($atThreshold - 1, $length))->toBeTrue()
        ->and(PlaybackCompletion::reachedAt($short, $length))->toBeFalse()
        ->and(PlaybackCompletion::reachedAt(10, 0))->toBeFalse();
});

test('a stop\'s share is in percent to two places, and a position past the end is all of it', function () {
    expect(PlaybackCompletion::shareAt(1, 3))->toBe(33.33)
        ->and(PlaybackCompletion::shareAt(5, 4))->toBe(100.0)
        ->and(PlaybackCompletion::shareAt(5, 0))->toBe(0.0);
});
