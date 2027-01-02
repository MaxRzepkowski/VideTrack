<?php

use App\Catalog\Data\CascadeLeaf;
use App\Catalog\Data\MediaSummary;
use Carbon\CarbonImmutable;

function leafAt(int ...$path): CascadeLeaf
{
    return new CascadeLeaf(1, null, 'episode', '1', 'Episode', null, null, true, $path);
}

test('leaves order number by number, not as text', function () {
    $leaves = [leafAt(10, 1), leafAt(2, 3), leafAt(2, 10), leafAt(9, 1)];

    usort($leaves, CascadeLeaf::compare(...));

    expect(array_map(fn (CascadeLeaf $leaf): array => $leaf->path, $leaves))->toBe([[2, 3], [2, 10], [9, 1], [10, 1]]);
});

test('a path comes before the longer paths it starts, and after a smaller sibling', function () {
    expect(CascadeLeaf::compare(leafAt(1), leafAt(1, 1)))->toBe(-1)
        ->and(CascadeLeaf::compare(leafAt(1, 1), leafAt(1)))->toBe(1)
        ->and(CascadeLeaf::compare(leafAt(2), leafAt(1, 5)))->toBe(1)
        ->and(CascadeLeaf::compare(leafAt(1, 2), leafAt(1, 2)))->toBe(0);
});

/** An episode as a provider lists it, read on 10 October 2026. */
function listedEpisode(int $season, int $number, ?string $date = '2020-01-01', ?string $time = null): CascadeLeaf
{
    return CascadeLeaf::listed(
        new MediaSummary(type: 'episode', ref: "1:{$season}:{$number}", provider: 'tmdb', title: 'Episode', releaseDate: $date, releaseTime: $time, number: $number, seasonNumber: $season),
        CarbonImmutable::parse('2026-10-10'),
    );
}

test('what comes before a leaf is every aired one on the way to it, across seasons', function () {
    $leaves = [listedEpisode(1, 1), listedEpisode(1, 2, '2030-01-01'), listedEpisode(1, 3), listedEpisode(2, 1), listedEpisode(2, 2)];

    expect(array_column(CascadeLeaf::airedBefore($leaves, '1:2:1'), 'ref'))->toBe(['1:1:1', '1:1:3'])
        ->and(CascadeLeaf::airedBefore($leaves, '1:1:1'))->toBe([])
        ->and(CascadeLeaf::airedBefore($leaves, '1:0:1'))->toBe([]);
});

test('a leaf numbered alike does not come before the other', function () {
    $twin = new CascadeLeaf(id: 0, parentId: null, type: 'episode', ref: 'twin', title: 'Twin', number: 2, runtime: null, aired: true, path: [1, 2]);

    expect(array_column(CascadeLeaf::airedBefore([listedEpisode(1, 1), $twin, listedEpisode(1, 2)], '1:1:2'), 'ref'))->toBe(['1:1:1']);
});

test('a listed episode has aired by its slot where it has one, by its day otherwise', function () {
    expect(listedEpisode(1, 1, '2026-10-10')->aired)->toBeTrue()
        ->and(listedEpisode(1, 1, '2026-10-11')->aired)->toBeFalse()
        ->and(listedEpisode(1, 1, '2026-10-10', '2026-10-11T01:00:00+00:00')->aired)->toBeFalse()
        ->and(listedEpisode(1, 1, null)->aired)->toBeFalse();
});
