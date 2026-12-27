<?php

use App\Enums\UpNextSort;
use App\Library\Data\UpNextOrderKeys;
use App\Support\TitleOrder;

/**
 * @param  list<int|float>|null  $remaining
 */
function shelfEntry(string $title, ?array $remaining = null, ?string $released = null, ?string $activity = null): UpNextOrderKeys
{
    return new UpNextOrderKeys($remaining, $released, TitleOrder::key($title, 'pl'), $activity);
}

/**
 * @param  array<string, UpNextOrderKeys>  $entries  title => entry
 * @return list<string> the titles
 */
function shelfOrder(UpNextSort $sort, array $entries): array
{
    uasort($entries, $sort->compare(...));

    return array_keys($entries);
}

test('activity puts the most recently touched first', function () {
    expect(shelfOrder(UpNextSort::Activity, [
        'Old' => shelfEntry('Old', activity: '2026-01-01'),
        'Never' => shelfEntry('Never'),
        'New' => shelfEntry('New', activity: '2026-03-01'),
    ]))->toBe(['New', 'Old', 'Never']);
});

test('least left first, an entry with nothing to measure by last', function () {
    expect(shelfOrder(UpNextSort::Remaining, [
        'Unknown' => shelfEntry('Unknown'),
        'Long' => shelfEntry('Long', [600, 12]),
        'Short' => shelfEntry('Short', [30, 1]),
        'Same minutes, fewer episodes' => shelfEntry('Same minutes, fewer episodes', [600, 10]),
    ]))->toBe(['Short', 'Same minutes, fewer episodes', 'Long', 'Unknown']);
});

test('freshest release first, an undated one last', function () {
    expect(shelfOrder(UpNextSort::Released, [
        'Undated' => shelfEntry('Undated'),
        'Older' => shelfEntry('Older', released: '2025-05-01'),
        'Newer' => shelfEntry('Newer', released: '2026-05-01'),
    ]))->toBe(['Newer', 'Older', 'Undated']);
});

test('titles in natural order, ties falling back to activity', function () {
    expect(shelfOrder(UpNextSort::Title, [
        'Season 10' => shelfEntry('Season 10'),
        'season 9' => shelfEntry('season 9', activity: '2026-01-01'),
        'Season 9' => shelfEntry('Season 9', activity: '2026-02-01'),
    ]))->toBe(['Season 9', 'season 9', 'Season 10']);
});

test("titles in the reader's alphabet: Ł after L, not after every Z", function () {
    expect(shelfOrder(UpNextSort::Title, [
        'Zero' => shelfEntry('Zero'),
        'Łowcy' => shelfEntry('Łowcy'),
        'Matka' => shelfEntry('Matka'),
        'Lalka' => shelfEntry('Lalka'),
    ]))->toBe(['Lalka', 'Łowcy', 'Matka', 'Zero']);
});
