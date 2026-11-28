<?php

use App\Integrations\Nuvio\NuvioApp;
use App\Integrations\Stremio\StremioApp;
use App\Integrations\Stremio\StremioWebApp;
use App\Integrations\WatchApps\PlayLink;
use App\Integrations\WatchApps\PlayTarget;

dataset('targets', [
    'a film' => [PlayTarget::film('tmdb', '603', 'tt0133093'),
        'stremio:///detail/movie/tt0133093/tt0133093',
        'https://web.stremio.com/#/detail/movie/tt0133093/tt0133093',
        'nuvio://imdb/movie/tt0133093', false],
    'a show' => [PlayTarget::show('tmdb', '1399', 'tt0944947'),
        'stremio:///detail/series/tt0944947',
        'https://web.stremio.com/#/detail/series/tt0944947',
        'nuvio://imdb/series/tt0944947', false],
    'a season' => [PlayTarget::show('tmdb', '1399', 'tt0944947', 2),
        'stremio:///detail/series/tt0944947?season=2',
        'https://web.stremio.com/#/detail/series/tt0944947?season=2',
        'nuvio://imdb/series/tt0944947', true],
    'an episode' => [PlayTarget::show('tmdb', '1399', 'tt0944947', 2, 5),
        'stremio:///detail/series/tt0944947/tt0944947:2:5',
        'https://web.stremio.com/#/detail/series/tt0944947/tt0944947:2:5',
        'nuvio://imdb/series/tt0944947', true],
    'a special' => [PlayTarget::show('tmdb', '1399', 'tt0944947', 0, 1),
        'stremio:///detail/series/tt0944947/tt0944947:0:1',
        'https://web.stremio.com/#/detail/series/tt0944947/tt0944947:0:1',
        'nuvio://imdb/series/tt0944947', true],
]);

test('each app links to the title, as far down as it reaches', function (PlayTarget $target, string $stremio, string $web, string $nuvio, bool $nuvioOpensShow) {
    expect((new StremioApp)->link($target))->toEqual(new PlayLink($stremio, 'Stremio'))
        ->and((new StremioWebApp)->link($target))->toEqual(new PlayLink($web, 'Stremio Web', opensBeside: true))
        ->and((new NuvioApp)->link($target))->toEqual(new PlayLink($nuvio, 'Nuvio', wholeShow: $nuvioOpensShow));
})->with('targets');

test('a title without an IMDb id has no Stremio page, and Nuvio falls back to its TMDB id', function () {
    $film = PlayTarget::film('tmdb', '603', null);
    $episode = PlayTarget::show('tmdb', '1399', null, 1, 1);

    expect((new StremioApp)->link($film))->toBeNull()
        ->and((new StremioWebApp)->link($episode))->toBeNull()
        ->and((new NuvioApp)->link($film)?->url)->toBe('nuvio://tmdb/movie/603')
        ->and((new NuvioApp)->link($episode))->toEqual(new PlayLink('nuvio://tmdb/series/1399', 'Nuvio', wholeShow: true));
});

test('Nuvio has nothing to find a title by without either id', function () {
    expect((new NuvioApp)->link(PlayTarget::film('elsewhere', '603', null)))->toBeNull();
});
