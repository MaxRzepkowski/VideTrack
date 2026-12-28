<?php

use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\PartBranch;
use App\Catalog\DatePrecision;
use App\Catalog\EpisodeMatch;
use App\Models\MediaItem;

function episodeCandidate(string $title, ?int $minutes, ?string $day = '2024-01-03', DatePrecision $precision = DatePrecision::Day): MediaItem
{
    return (new MediaItem)->setDateFormat('Y-m-d H:i:s')->setRawAttributes([
        'type' => 'episode', 'title' => $title, 'runtime' => $minutes, 'release_date' => $day, 'release_date_precision' => $precision->value,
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

test('only an unambiguous listing can replace a missing episode', function () {
    $old = episodeCandidate('The Crossing', 42);
    $new = new MediaSummary('episode', '1:0:1', 'catalog', 'The Crossing', releaseDate: '2024-01-03');
    $incoming = [$new->key() => new PartBranch($new, [], null)];
    $other = episodeCandidate('Another story', 42);

    expect(EpisodeMatch::replacements([$old], $incoming, [$other]))->toBe([$new->key() => $old])
        ->and(EpisodeMatch::replacements([$old, clone $old], $incoming, []))->toBeEmpty()
        ->and(EpisodeMatch::replacements([$old], $incoming, [clone $old]))->toBeEmpty()
        ->and(EpisodeMatch::replacements([$old], [], [clone $old]))->toBeEmpty()
        ->and(EpisodeMatch::replacements([$other], $incoming, [clone $old]))->toBeEmpty();
});
