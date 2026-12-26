<?php

use App\Catalog\Providers\Tmdb\TmdbLanguages;

test('codes only TMDB uses become the common tags, the rest stay', function () {
    expect(TmdbLanguages::tag('cn'))->toBe('yue')
        ->and(TmdbLanguages::tag('xx'))->toBe('zxx')
        ->and(TmdbLanguages::tag('de'))->toBe('de')
        ->and(TmdbLanguages::original(['original_language' => 'cn']))->toBe('yue')
        ->and(TmdbLanguages::original([]))->toBeNull();
});

test('the spoken languages leave out what names no language', function () {
    $spoken = [['iso_639_1' => 'cn'], ['iso_639_1' => 'xx'], ['english_name' => 'German'], ['iso_639_1' => 'de']];

    expect(TmdbLanguages::spoken(['spoken_languages' => $spoken]))->toBe(['yue', 'de'])
        ->and(TmdbLanguages::spoken([]))->toBe([]);
});
