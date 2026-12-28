<?php

use App\Support\Database\SqliteUsage;

test('space for a copy counts pages even when the file has not caught up with the log', function () {
    $usage = new SqliteUsage(fileBytes: 1000, logicalBytes: 2000, unusedBytes: 500, logBytes: 3000);

    expect($usage->usedBytes())->toBe(1500)
        ->and($usage->unusedShare())->toBe(0.25);
});

test('unused pages counted past the file\'s end leave nothing used, never less', function () {
    expect((new SqliteUsage(fileBytes: 1000, logicalBytes: 1000, unusedBytes: 1200, logBytes: 0))->usedBytes())->toBe(0);
});

test('the unused share is the unused part of the file', function () {
    expect((new SqliteUsage(fileBytes: 1000, logicalBytes: 1000, unusedBytes: 250, logBytes: 0))->unusedShare())->toBe(0.25);
});

test('an empty file has no unused share', function () {
    expect((new SqliteUsage(fileBytes: 0, logicalBytes: 0, unusedBytes: 0, logBytes: 0))->unusedShare())->toBe(0.0);
});
