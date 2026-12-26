<?php

use App\Catalog\Providers\Tmdb\TmdbDiscoverFilters;

test('the keywords an address names are read once each, refs only, up to the limit', function (mixed $requested, array $refs) {
    expect(TmdbDiscoverFilters::keywordRefs($requested))->toBe($refs);
})->with([
    'a list with repeats and words' => [['9715', 'dragons', '9715', '6091', ['1']], ['9715', '6091']],
    'one typed by hand' => ['9715', ['9715']],
    'past the limit' => [
        array_map(strval(...), range(1, TmdbDiscoverFilters::MAX_KEYWORDS + 2)),
        array_map(strval(...), range(1, TmdbDiscoverFilters::MAX_KEYWORDS)),
    ],
    'none' => [null, []],
]);
