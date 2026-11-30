<?php

use App\Tasks\Backups\Retention;
use Carbon\CarbonImmutable;

/**
 * @param  list<string>  $moments
 * @return array<string, CarbonImmutable>
 */
function backupsMadeAt(array $moments): array
{
    $made = [];

    foreach ($moments as $moment) {
        $made[$moment] = CarbonImmutable::parse($moment);
    }

    return $made;
}

test('the newest backup of each of the last days stays', function () {
    $kept = (new Retention(daily: 3, weekly: 0))->kept(backupsMadeAt([
        '2026-11-27 03:00', '2026-11-28 03:00', '2026-11-28 14:00', '2026-11-29 03:00', '2026-11-30 03:00',
    ]));

    expect($kept)->toBe(['2026-11-30 03:00', '2026-11-29 03:00', '2026-11-28 14:00']);
});

test('the newest backup of each of the last weeks stays beside the days', function () {
    $nights = [];

    for ($day = 0; $day < 40; $day++) {
        $nights[] = CarbonImmutable::parse('2026-11-30 03:00')->subDays($day)->format('Y-m-d H:i');
    }

    $kept = (new Retention(daily: 7, weekly: 4))->kept(backupsMadeAt($nights));

    // Monday 30 November opens a week: its Sunday is the newest of the week before, and so on back.
    expect($kept)->toBe([
        '2026-11-30 03:00', '2026-11-29 03:00', '2026-11-28 03:00', '2026-11-27 03:00',
        '2026-11-26 03:00', '2026-11-25 03:00', '2026-11-24 03:00', '2026-11-22 03:00', '2026-11-15 03:00',
    ]);
});

test('nothing made, nothing kept', function () {
    expect((new Retention(daily: 7, weekly: 4))->kept([]))->toBe([]);
});

test('the kept backups reach back as far as the longer of the days and the weeks', function () {
    $now = CarbonImmutable::parse('2026-11-30 03:00');

    expect((new Retention(daily: 7, weekly: 4))->horizon($now)->toDateString())->toBe('2026-11-02')
        ->and((new Retention(daily: 10, weekly: 0))->horizon($now)->toDateString())->toBe('2026-11-16');
});
