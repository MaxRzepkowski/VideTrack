<?php

use App\Catalog\MatureContent;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use App\Catalog\Providers\Hardcover\HardcoverProvider;
use App\Catalog\Providers\Igdb\IgdbProvider;
use App\Catalog\Providers\Mal\MalProvider;
use App\Catalog\Providers\Tmdb\TmdbProvider;
use App\Catalog\Providers\Tvmaze\TvmazeClient;
use App\Catalog\Wikidata\WikidataClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('every request to a catalogue service names the instance', function (Closure $ask) {
    $ask();

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0]);

    expect($requests)->not->toBeEmpty()
        ->and($requests->reject(fn (Request $request): bool => $request->header('User-Agent') === [config()->string('tracker.http.user_agent')])->all())
        ->toBe([]);
})->with([
    'TMDB' => [function () {
        Http::fake(['api.themoviedb.org/*' => Http::response(jsonFixture('tmdb/search'))]);
        app(TmdbProvider::class)->search('matrix', 'en', MatureContent::Suggestive);
    }],
    'IGDB and its Twitch sign-in' => [function () {
        enableGamesModule();
        Http::fake(['*/games' => Http::response(jsonFixture('igdb/search'))]);
        app(IgdbProvider::class)->search('hollow knight', 'en', MatureContent::Suggestive);
    }],
    'MyAnimeList' => [function () {
        enableMangaModule();
        Http::fake(['api.myanimelist.net/*' => Http::response(jsonFixture('mal/search'))]);
        app(MalProvider::class)->search('berserk', 'en', MatureContent::Suggestive);
    }],
    'Hardcover' => [function () {
        enableBooksModule();
        fakeHardcover(['Search' => 'search']);
        app(HardcoverProvider::class)->search('hobbit', 'en', MatureContent::Suggestive);
    }],
    'ComicVine' => [function () {
        enableComicsModule();
        Http::fake(['comicvine.gamespot.com/*' => Http::response(jsonFixture('comicvine/search'))]);
        app(ComicVineProvider::class)->search('sandman', 'en', MatureContent::Suggestive);
    }],
    'TVmaze' => [function () {
        Http::fake(['api.tvmaze.com/*' => Http::response(null, 404)]);
        app(TvmazeClient::class)->get('/lookup/shows', ['thetvdb' => 404404]);
    }],
]);

test('Wikidata hears the name its operator gave it, which may carry a contact', function () {
    config(['tracker.wikidata.user_agent' => 'VideTrack/1.0 (+https://example.com; ops@example.com)']);
    Http::fake(['query.wikidata.org/*' => Http::response(['results' => ['bindings' => []]])]);

    app(WikidataClient::class)->select('SELECT ?item WHERE {}');

    Http::assertSent(fn (Request $request): bool => $request->header('User-Agent') === ['VideTrack/1.0 (+https://example.com; ops@example.com)']);
});
