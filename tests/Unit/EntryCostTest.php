<?php

use App\Catalog\ProgressUnit;
use App\Library\Data\EntryCost;

test('time watched and time played add up apart, and only what is read has no logged minutes', function (?ProgressUnit $unit, string $bucket, int $minutes) {
    $cost = new EntryCost($unit, 90);

    expect($cost->bucket())->toBe($bucket)
        ->and($cost->loggedMinutes())->toBe($minutes);
})->with([
    'a viewing' => [null, 'watch', 90],
    'a playthrough' => [ProgressUnit::Minutes, 'minutes', 90],
    'pages' => [ProgressUnit::Pages, 'pages', 0],
    'chapters' => [ProgressUnit::Chapters, 'chapters', 0],
    'issues' => [ProgressUnit::Issues, 'issues', 0],
]);
