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

test('a stop in the closing minutes counts short of the threshold once past the floor, and a short playback stopped halfway does not', function (int $position, int $length, bool $finished) {
    expect(PlaybackCompletion::finished(Playback::at($position, $length)))->toBe($finished);
})->with([
    // A short episode left in its credits, short of the threshold.
    'in the credits of a short episode' => [fn () => 24 * 60 - config()->integer('tracker.scrobble.credits_minutes') * 60 + 30, 24 * 60, true],
    'a minute more to go than the credits run' => [fn () => 30 * 60 - (config()->integer('tracker.scrobble.credits_minutes') + 1) * 60, 30 * 60, false],
    // A short cartoon: a few minutes to go is most of it.
    'a short film stopped before the floor' => [fn () => intdiv(11 * 60 * (config()->integer('tracker.scrobble.credits_floor') - 1), 100), 11 * 60, false],
    'a short film past the floor' => [fn () => intdiv(11 * 60 * config()->integer('tracker.scrobble.credits_floor'), 100), 11 * 60, true],
    'a long film in its last minutes is past the threshold anyway' => [130 * 60, 136 * 60, true],
]);
