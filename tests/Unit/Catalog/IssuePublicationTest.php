<?php

use App\Catalog\Data\IssuePublication;

test('a date of sale from either record wins over a cover date and details settle ties', function () {
    $listing = new IssuePublication('1993-08-19', '1993-10-01', 'https://example.test/500.jpg');
    $detail = new IssuePublication(null, '1993-10-31', null);
    $card = $detail->withFallback($listing);
    expect($card->releaseDate())->toBe('1993-08-19')
        ->and($card->coverDate)->toBe('1993-10-31')
        ->and($card->posterPath)->toBe('https://example.test/500.jpg')
        ->and($detail->releaseDate())->toBe('1993-10-31')
        ->and($listing->withFallback($detail)->coverDate)->toBe('1993-10-01')
        ->and((new IssuePublication('1993-08-18', null, null))->withFallback($listing)->releaseDate())->toBe('1993-08-18');
});

test('missing or malformed cached fields do not invent a date or an image', function () {
    $card = IssuePublication::fromCache(['saleDate' => '2025-02-29', 'coverDate' => 2025, 'posterPath' => 'not a URL']);
    expect($card->releaseDate())->toBeNull()->and($card->posterPath)->toBeNull();
});
