<?php

use App\Catalog\DatePrecision;
use App\Catalog\Providers\Mal\MalDate;

test('a MyAnimeList date is read from the first day of what it names', function (string $written, string $day, DatePrecision $precision) {
    $date = MalDate::read($written);

    expect($date?->day->toDateString())->toBe($day)
        ->and($date?->precision)->toBe($precision);
})->with([
    'a year' => ['2004', '2004-01-01', DatePrecision::Year],
    'a year, zeros for the rest' => ['2004-00-00', '2004-01-01', DatePrecision::Year],
    'a month' => ['2004-03', '2004-03-01', DatePrecision::Month],
    'a month, zeros for the day' => ['2004-03-00', '2004-03-01', DatePrecision::Month],
    'a day' => ['2004-03-15', '2004-03-15', DatePrecision::Day],
]);

test('a MyAnimeList date that names no day of the calendar is none', function (mixed $written) {
    expect(MalDate::read($written))->toBeNull();
})->with([
    'missing' => [null],
    'blank' => [''],
    'zeros' => ['0000-00-00'],
    'a day the month does not have' => ['2004-02-30'],
    'a thirteenth month' => ['2004-13'],
    'a word' => ['soon'],
]);
