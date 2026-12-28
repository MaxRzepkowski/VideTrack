<?php

use App\Catalog\DatePrecision;
use App\Catalog\EpisodeMatch;
use App\Models\MediaItem;

function episodeCandidate(string $title, ?int $minutes, ?string $day = '2024-01-03', DatePrecision $precision = DatePrecision::Day): MediaItem
{
    return (new MediaItem)->setDateFormat('Y-m-d H:i:s')->setRawAttributes([
        'title' => $title, 'runtime' => $minutes, 'release_date' => $day, 'release_date_precision' => $precision->value,
    ]);
}

test('a placeholder title needs a known matching runtime', function (string $title, ?int $runtime, bool $matches) {
    $old = episodeCandidate($title, 42);
    $new = episodeCandidate('The Crossing', $runtime);
    expect(EpisodeMatch::unique($old, [$new]))->toBe($matches ? $new : null);
})->with([
    ['Episode 7', 42, true],
    ['Odcinek 7', 42, true],
    ['Episode 7', 41, false],
    ['Episode 7', null, false],
    ['Another story', 42, false],
]);

test('missing dates, approximate dates, or two matches leave the choice to the viewer', function () {
    $old = episodeCandidate('The Crossing', 42);
    $new = episodeCandidate('The crossing!', 44);
    $unknown = episodeCandidate($old->title, 42, null);
    $month = episodeCandidate($old->title, 42, '2024-01-03', DatePrecision::Month);
    $otherDay = episodeCandidate($old->title, 42, '2024-01-04');

    expect(EpisodeMatch::unique($old, [$new]))->toBe($new)
        ->and(EpisodeMatch::unique($old, [$unknown, $month, $otherDay]))->toBeNull()
        ->and(EpisodeMatch::unique($month, [$new]))->toBeNull()
        ->and(EpisodeMatch::unique($unknown, [$unknown]))->toBeNull()
        ->and(EpisodeMatch::unique($old, [$new, clone $new]))->toBeNull();
});
