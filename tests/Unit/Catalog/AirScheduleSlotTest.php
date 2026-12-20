<?php

use App\Catalog\AirSchedule;

test('a slot belongs to an episode within a day of its air date', function (string $airstamp, ?string $releaseDate, bool $kept) {
    $slot = AirSchedule::slotOn($airstamp, $releaseDate);

    expect($slot === null ? null : $slot->equalTo(new DateTimeImmutable($airstamp)))->toBe($kept ? true : null);
})->with([
    'on the air date' => ['2026-03-09T20:00:00+00:00', '2026-03-09', true],
    'the next UTC day (21:00 in New York)' => ['2026-03-10T01:00:00+00:00', '2026-03-09', true],
    'the UTC day before (01:00 in Tokyo)' => ['2026-03-08T16:00:00+00:00', '2026-03-09', true],
    'two days after' => ['2026-03-11T01:00:00+00:00', '2026-03-09', false],
    'two days before' => ['2026-03-07T20:00:00+00:00', '2026-03-09', false],
    'another month (another season numbering)' => ['2025-11-04T01:00:00+00:00', '2026-03-09', false],
    'an episode without an air date' => ['2026-03-09T20:00:00+00:00', null, false],
    'a stamp with its own offset, read in UTC' => ['2026-03-09T21:00:00-05:00', '2026-03-10', true],
]);

test('no slot gives no time', function (?string $airstamp) {
    expect(AirSchedule::slotOn($airstamp, '2026-03-09'))->toBeNull();
})->with(['missing' => [null], 'empty' => ['']]);
