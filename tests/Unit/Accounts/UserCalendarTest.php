<?php

use App\Accounts\UserCalendar;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

test("a moment falls on the day of the user's own calendar", function (string $timezone, string $day) {
    expect((new UserCalendar($timezone))->day(CarbonImmutable::parse('2026-03-01 23:30', 'UTC')))->toBe($day);
})->with([
    'east of Greenwich, already the next day' => ['Europe/Warsaw', '2026-03-02'],
    'west of it, still the same' => ['America/New_York', '2026-03-01'],
]);

test("a stored timestamp falls on the user's day, read on the instance's clock", function (string $instance, string $stamp, string $day) {
    onClock($instance, fn () => expect((new UserCalendar('Europe/Warsaw'))->dayOfStored($stamp))->toBe($day)
        ->and((new UserCalendar('Europe/Warsaw'))->day(CarbonImmutable::parse($stamp)))->toBe($day));
})->with([
    'a UTC instance, past midnight in winter' => ['UTC', '2026-03-28 23:00:00', '2026-03-29'],
    'a UTC instance, the last minute of a summer day' => ['UTC', '2026-03-29 21:59:00', '2026-03-29'],
    'a UTC instance, past midnight in summer' => ['UTC', '2026-10-24 22:00:00', '2026-10-25'],
    'an instance west of the user' => ['America/New_York', '2026-10-25 19:00:00', '2026-10-26'],
    'an instance on the user\'s zone' => ['Europe/Warsaw', '2026-10-25 00:30:00', '2026-10-25'],
]);

test('no moment is no day', function () {
    expect((new UserCalendar('UTC'))->day(null))->toBeNull();
});

test("a day begins and ends at the user's own midnight", function () {
    $calendar = new UserCalendar('Europe/Warsaw');

    expect($calendar->startOf('2026-03-02')->utc()->toDateTimeString())->toBe('2026-03-01 23:00:00')
        ->and($calendar->endOf('2026-03-02')->utc()->toDateTimeString())->toBe('2026-03-02 22:59:59');
});

test("a written time is the user's wall clock unless it carries an offset", function (string $format, string $text, string $utc) {
    expect((new UserCalendar('Europe/Warsaw'))->read($format, $text)->utc()->toDateTimeString())->toBe($utc);
})->with([
    'without an offset' => ['!Y-m-d\TH:i', '2026-03-01T21:30', '2026-03-01 20:30:00'],
    'with its own offset' => ['!Y-m-d\TH:iP', '2026-03-01T21:30-05:00', '2026-03-02 02:30:00'],
]);

test('a written time refuses what is not in its format, or not on the calendar', function (string $format, string $text) {
    (new UserCalendar('UTC'))->read($format, $text);
})->throws(InvalidFormatException::class)->with([
    'a day where a time is due' => ['!Y-m-d\TH:i', '2026-03-01'],
    'February 30th' => ['!Y-m-d', '2026-02-30'],
]);

test('a day edge refuses what is not a day', function () {
    (new UserCalendar('UTC'))->startOf('next week');
})->throws(InvalidFormatException::class);

test("today is the user's, already tomorrow east of a server still on today", function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-10 23:30', 'UTC'));

    try {
        expect((new UserCalendar('Europe/Warsaw'))->today()->toDateString())->toBe('2026-10-11')
            ->and((new UserCalendar('America/New_York'))->today()->toDateString())->toBe('2026-10-10');
    } finally {
        CarbonImmutable::setTestNow();
    }
});
