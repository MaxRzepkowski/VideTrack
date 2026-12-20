<?php

use App\Catalog\Data\MediaSummary;
use App\Catalog\DatePrecision;
use App\Tracking\UpcomingTitleWindow;

function credited(string $date, DatePrecision $precision, string $type = 'game'): MediaSummary
{
    return new MediaSummary(type: $type, ref: '1', provider: 'igdb', title: 'Title', releaseDate: $date, releasePrecision: $precision);
}

test('a title known only to its year is upcoming while the year runs, whichever day stands in for it', function () {
    $window = app(UpcomingTitleWindow::class);

    expect($window->admits(credited('2026-01-01', DatePrecision::Year)))->toBeTrue()
        ->and($window->admits(credited('2026-07-01', DatePrecision::Quarter)))->toBeFalse()
        ->and($window->admits(credited('2026-10-01', DatePrecision::Month)))->toBeTrue()
        ->and($window->admits(credited('2026-10-10', DatePrecision::Day)))->toBeFalse();
});

test('what is still ahead comes first, the soonest by the last day it may mean', function () {
    $window = app(UpcomingTitleWindow::class);
    $titles = [
        'year' => credited('2026-01-01', DatePrecision::Year),
        'november' => credited('2026-11-20', DatePrecision::Day),
        'past' => credited('2025-03-01', DatePrecision::Day),
    ];

    uasort($titles, $window->compare(...));

    expect(array_keys($titles))->toBe(['november', 'year', 'past']);
});
