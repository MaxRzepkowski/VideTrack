<?php

use App\Accounts\UserCalendar;
use App\Catalog\Data\MediaSummary;
use App\Tracking\Releases\ReleaseEntry;

function episodeEntry(string $releaseDate, ?string $releaseTime): ReleaseEntry
{
    return new ReleaseEntry(
        new MediaSummary(type: 'episode', ref: '1399:1:1', provider: 'tmdb', title: 'Pilot', releaseDate: $releaseDate, releaseTime: $releaseTime),
        rootId: 1,
        rootType: 'show',
    );
}

test("a broadcast slot stands on the viewer's day of it", function (string $timezone, string $day) {
    // Monday 21:00 in New York.
    expect(episodeEntry('2026-10-12', '2026-10-13T01:00:00+00:00')->dayFor(new UserCalendar($timezone)))->toBe($day);
})->with([
    'a zone ahead' => ['Europe/Warsaw', '2026-10-13'],
    'the broadcaster\'s own zone' => ['America/New_York', '2026-10-12'],
    'a zone further behind' => ['Pacific/Honolulu', '2026-10-12'],
]);

test('a release without a slot stays on its own date in every zone', function (string $timezone) {
    expect(episodeEntry('2026-10-12', null)->dayFor(new UserCalendar($timezone)))->toBe('2026-10-12');
})->with(['Europe/Warsaw', 'Pacific/Kiritimati', 'Pacific/Pago_Pago']);
