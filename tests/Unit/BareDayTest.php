<?php

use App\Support\BareDay;

test('a bare day is a text naming a calendar day with no hour', function (mixed $value, ?array $parts) {
    expect(BareDay::parts($value))->toBe($parts)
        ->and(BareDay::is($value))->toBe($parts !== null);
})->with([
    'with dashes' => ['2026-03-01', [2026, 3, 1]],
    'with slashes, padded' => [' 2026/03/01 ', [2026, 3, 1]],
    'with single digits' => ['2026/3/1', [2026, 3, 1]],
    'with its hour' => ['2026-03-01 20:00:00+00:00', null],
    'ISO with a zone' => ['2026-03-01T00:00:00Z', null],
    'blank' => ['', null],
    'not text' => [20260301, null],
]);
