<?php

use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaTypeRegistry;
use App\Http\CardPages;
use App\Tracking\Releases\ReleaseEntry;
use App\Tracking\Surfaces\FeedItems;

test('a calendar identifier distinguishes the set of platforms even when a name contains a comma', function () {
    $items = new FeedItems(new CardPages(new MediaTypeRegistry));
    $media = new MediaSummary('game', '4', 'catalog', 'Voyage', releaseDate: '2026-02-12');
    $uid = fn (array $platforms): string => $items->uid(new ReleaseEntry($media, 12, 'game', itemId: 12, platforms: $platforms));

    expect($uid(['A, B', 'C']))->toBe($uid(['C', 'A, B']))
        ->not->toBe($uid(['A', 'B, C']));
});
