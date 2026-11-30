<?php

use App\Support\Database\SqliteUsage;

test('the used bytes are the file less its unused pages', function () {
    expect((new SqliteUsage(fileBytes: 1000, unusedBytes: 800, logBytes: 50))->usedBytes())->toBe(200);
});

test('unused pages counted past the file\'s end leave nothing used, never less', function () {
    expect((new SqliteUsage(fileBytes: 1000, unusedBytes: 1200, logBytes: 0))->usedBytes())->toBe(0);
});

test('the unused share is the unused part of the file', function () {
    expect((new SqliteUsage(fileBytes: 1000, unusedBytes: 250, logBytes: 0))->unusedShare())->toBe(0.25);
});

test('an empty file has no unused share', function () {
    expect((new SqliteUsage(fileBytes: 0, unusedBytes: 0, logBytes: 0))->unusedShare())->toBe(0.0);
});
