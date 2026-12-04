<?php

use App\Catalog\TitleStore;
use Illuminate\Support\Facades\Http;

/*
 * A title read through the API names itself in every catalogue known for it:
 * its own catalogue's id, then the other catalogues' its provider gave.
 */

test('a film carries its own id, its IMDb id and its Wikidata item', function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $this->getJson('/api/v1/media/movie/603')
        ->assertOk()
        ->assertJsonPath('data.ids', ['tmdb' => '603', 'imdb' => 'tt0133093', 'wikidata' => 'Q83495']);
});

test('a show carries its TheTVDB id too', function () {
    $show = jsonFixture('tmdb/tv');
    $show['external_ids'] = ['imdb_id' => 'tt0944947', 'tvdb_id' => 121361, 'wikidata_id' => 'Q23572'];
    Http::fake(['*/tv/1399*' => Http::response($show), ...providerDictionaryFakes()]);
    apiUser(['read']);

    $this->getJson('/api/v1/media/show/1399')
        ->assertOk()
        ->assertJsonPath('data.ids', ['tmdb' => '1399', 'imdb' => 'tt0944947', 'tvdb' => '121361', 'wikidata' => 'Q23572']);
});

test("an episode carries its own ids, not its show's, and a season none", function () {
    $episode = jsonFixture('tmdb/episode');
    $episode['external_ids'] = ['imdb_id' => 'tt1480055', 'tvdb_id' => 3254641, 'wikidata_id' => 'Q3743789'];
    Http::fake([
        '*/tv/1399/season/1/episode/1*' => Http::response($episode),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => Http::response(jsonFixture('tmdb/tv')),
        ...providerDictionaryFakes(),
    ]);
    apiUser(['read']);

    // An episode is numbered inside its show: no id of the show's catalogue is its own.
    $this->getJson('/api/v1/media/episode/1399:1:1')
        ->assertOk()
        ->assertJsonPath('data.ids', ['imdb' => 'tt1480055', 'tvdb' => '3254641', 'wikidata' => 'Q3743789']);

    $this->getJson('/api/v1/media/season/1399:1')->assertOk()->assertJsonPath('data.ids', []);
});

test('a book carries its ISBN and its Goodreads id beside its own', function () {
    enableBooksModule();
    fakeHardcover(['Details' => 'book']);
    apiUser(['read']);

    $this->getJson('/api/v1/media/book/2459845')
        ->assertOk()
        ->assertJsonPath('data.ids.hardcover', '2459845')
        ->assertJsonPath('data.ids.isbn', '9780618260300')
        ->assertJsonPath('data.ids.goodreads', '3686567');
});

test('a game carries the id of its own catalogue', function () {
    enableGamesModule();
    Http::fake(['*/multiquery' => Http::response(igdbGamePage(jsonFixture('igdb/game')))]);
    apiUser(['read']);

    $this->getJson('/api/v1/media/game/7346')->assertOk()->assertJsonPath('data.ids.igdb', '7346');
});

test('a title in the library keeps its ids while its catalogue is down', function () {
    $outage = providerOutage(fn () => Http::response(jsonFixture('tmdb/movie')));
    app(TitleStore::class)->persist('movie', '603', 'en');
    $outage();
    apiUser(['read']);

    $this->getJson('/api/v1/media/movie/603')
        ->assertOk()
        ->assertJsonPath('meta.fromLibrary', true)
        ->assertJsonPath('data.ids', ['tmdb' => '603', 'imdb' => 'tt0133093', 'wikidata' => 'Q83495']);
});
