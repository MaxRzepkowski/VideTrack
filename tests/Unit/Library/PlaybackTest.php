<?php

use App\Library\Playback;

test('a stop\'s share is in percent to two places, and a position past the end is all of it', function () {
    expect(Playback::at(1, 3)->share)->toBe(33.33)
        ->and(Playback::at(5, 4)->share)->toBe(100.0)
        ->and(Playback::at(5, 0)->share)->toBe(0.0);
});

test('the time left is counted in seconds of the units the length was sent in, and none past the end', function () {
    expect(Playback::at(1_523_500, 1_798_176, 1000)->remainingSeconds)->toBe(274)
        ->and(Playback::at(15_230_000_000, 17_980_000_000, 10_000_000)->remainingSeconds)->toBe(275)
        ->and(Playback::at(5, 4)->remainingSeconds)->toBe(0)
        ->and(Playback::at(5, 0)->remainingSeconds)->toBeNull();
});

test('a share alone leaves the time to go unknown unless a length is given, and stays within the whole', function () {
    expect(Playback::ofShare(80.0, null)->remainingSeconds)->toBeNull()
        ->and(Playback::ofShare(80.0, 1200)->remainingSeconds)->toBe(240)
        ->and(Playback::ofShare(80.0, 0)->remainingSeconds)->toBeNull()
        ->and(Playback::ofShare(120.0, 1200)->share)->toBe(100.0)
        ->and(Playback::ofShare(120.0, 1200)->remainingSeconds)->toBe(0)
        ->and(Playback::ofShare(-5.0, 1200)->share)->toBe(0.0);
});
