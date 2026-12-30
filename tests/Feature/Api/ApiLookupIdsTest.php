<?php

use App\Actions\Library\RateItem;
use App\Http\Requests\Api\V1\LookupIdsRequest;
use App\Models\ExternalIdMapping;
use App\Models\MediaItem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * Titles named by their ids in other catalogs: each found here with its
 * card, the caller's state and every id it goes by.
 */

/**
 * The book catalog maps the Goodreads id to The Hobbit, whose own edition's Goodreads id is the
 * fixture's; Wikidata, where asked, names items by Goodreads ids.
 *
 * @param  array<string, string>  $wikidata  item => Goodreads id
 */
function fakeBookByGoodreads(string $goodreadsId, array $wikidata = []): void
{
    Http::fake(function (Request $request) use ($goodreadsId, $wikidata) {
        if (str_contains($request->url(), 'wikidata.org')) {
            return Http::response(wikidataIdsAnswer('goodreads', $wikidata));
        }

        return Http::response(str_contains((string) data_get($request->data(), 'query'), 'query ByGoodreads')
            ? ['data' => ['book_mappings' => [['external_id' => $goodreadsId, 'book_id' => 2459845]]]]
            : jsonFixture('hardcover/book'));
    });
}

function lookupIds(array $ids): TestResponse
{
    return test()->postJson('/api/v1/lookup/ids', ['ids' => $ids]);
}

test('an IMDb id finds the film, with its state and all its ids', function () {
    Http::fake([
        '*/find/tt0133093?*external_source=imdb_id*' => Http::response(['movie_results' => [['id' => 603]]]),
        '*/movie/603*' => Http::response(jsonFixture('tmdb/movie')),
        ...providerDictionaryFakes(),
    ]);
    $user = apiUser(['read']);
    app(RateItem::class)->execute($user, MediaItem::factory()->movie()->create(['provider_ref' => '603']), 9);

    lookupIds([['source' => 'imdb', 'id' => 'tt0133093', 'type' => 'movie']])
        ->assertOk()
        ->assertJsonPath('data.0.source', 'imdb')
        ->assertJsonPath('data.0.media.ref', '603')
        ->assertJsonPath('data.0.media.state.rating', 9)
        ->assertJsonPath('data.0.ids', ['tmdb' => '603', 'imdb' => 'tt0133093', 'wikidata' => 'Q83495'])
        ->assertJsonPath('data.0.unavailable', false);
});

test("a film's Wikidata item is asked about at the film catalog, not at Wikidata", function () {
    Http::fake([
        '*/find/Q83495?*external_source=wikidata_id*' => Http::response(['movie_results' => [['id' => 603]]]),
        '*/movie/603*' => Http::response(jsonFixture('tmdb/movie')),
        ...providerDictionaryFakes(),
    ]);
    apiUser(['read']);

    lookupIds([['source' => 'wikidata', 'id' => 'Q83495', 'type' => 'movie']])->assertOk()->assertJsonPath('data.0.media.ref', '603');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'wikidata.org'));
});

test("a catalog's own id is the ref: nothing is translated", function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);
    apiUser(['read']);

    lookupIds([['source' => 'tmdb', 'id' => '603', 'type' => 'movie']])
        ->assertOk()
        ->assertJsonPath('data.0.ids.imdb', 'tt0133093');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/find/'));
});

test("an episode's own IMDb id finds the episode, not its show", function () {
    Http::fake([
        '*/find/tt1480055?*' => Http::response(['tv_episode_results' => [['show_id' => 1399, 'season_number' => 1, 'episode_number' => 1]]]),
        '*/tv/1399/season/1/episode/1*' => Http::response(jsonFixture('tmdb/episode')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => Http::response(jsonFixture('tmdb/tv')),
        ...providerDictionaryFakes(),
    ]);
    apiUser(['read']);

    lookupIds([['source' => 'imdb', 'id' => 'tt1480055', 'type' => 'episode']])
        ->assertOk()
        ->assertJsonPath('data.0.media.type', 'episode')
        ->assertJsonPath('data.0.media.ref', '1399:1:1')
        ->assertJsonPath('data.0.ids', ['imdb' => 'tt1480055']);
});

test("games' Wikidata items are asked about together, once, and remembered", function () {
    enableGamesModule();
    $sparql = 0;
    Http::fake(function (Request $request) use (&$sparql) {
        if (str_contains($request->url(), 'wikidata.org')) {
            $sparql++;

            return Http::response(wikidataIdsAnswer('game', ['Q20077375' => '7346']));
        }

        return Http::response(igdbGamePage(jsonFixture('igdb/game')));
    });
    apiUser(['read']);

    $response = lookupIds([
        ['source' => 'wikidata', 'id' => 'Q20077375', 'type' => 'game'],
        ['source' => 'wikidata', 'id' => 'Q1', 'type' => 'game'],
    ])
        ->assertOk()
        ->assertJsonPath('data.0.media.ref', '7346')
        // The game's catalog keeps no Wikidata item; the one asked for names it all the same.
        ->assertJsonPath('data.0.ids', ['igdb' => '7346', 'wikidata' => 'Q20077375'])
        ->assertJsonPath('data.1.media', null);

    // Decoding into associative arrays would also accept a list for an empty map.
    expect(json_decode($response->content(), flags: JSON_THROW_ON_ERROR)->data[1]->ids)->toEqual(new stdClass);

    expect($sparql)->toBe(1)
        ->and(ExternalIdMapping::query()->where('external_ref', 'Q20077375')->value('provider_ref'))->toBe('7346');
});

test("a book's Wikidata item leads through its Goodreads id to the book catalog", function () {
    enableBooksModule();
    fakeBookByGoodreads('3686567', wikidata: ['Q74287' => '3686567']);
    apiUser(['read']);

    lookupIds([['source' => 'wikidata', 'id' => 'Q74287', 'type' => 'book']])
        ->assertOk()
        ->assertJsonPath('data.0.media.ref', '2459845')
        ->assertJsonPath('data.0.ids.goodreads', '3686567')
        ->assertJsonPath('data.0.ids.wikidata', 'Q74287');
});

test("an id of a source the title's catalog keeps its own of leaves the catalog's in place", function () {
    enableBooksModule();
    fakeBookByGoodreads('5907');
    apiUser(['read']);

    // Another edition's Goodreads id finds the book, whose own edition is the one it names.
    lookupIds([['source' => 'goodreads', 'id' => '5907', 'type' => 'book']])
        ->assertOk()
        ->assertJsonPath('data.0.media.ref', '2459845')
        ->assertJsonPath('data.0.ids.goodreads', '3686567');
});

test('an id nobody knows is found nowhere; a catalog that cannot be asked says so', function () {
    Http::fake([
        '*/find/tt0000001?*' => Http::response(['movie_results' => []]),
        '*/find/tt0000002?*' => Http::response([], 500),
    ]);
    apiUser(['read']);

    lookupIds([
        ['source' => 'imdb', 'id' => 'tt0000001', 'type' => 'movie'],
        ['source' => 'imdb', 'id' => 'tt0000002', 'type' => 'movie'],
    ])
        ->assertOk()
        ->assertJsonPath('data.0.media', null)
        ->assertJsonPath('data.0.unavailable', false)
        ->assertJsonPath('data.1.media', null)
        ->assertJsonPath('data.1.unavailable', true);
});

test('what cannot be looked up by an id is refused before anything is asked', function (array $ids, string $field) {
    apiUser(['read']);

    lookupIds($ids)->assertUnprocessable()->assertJsonValidationErrors($field);

    Http::assertNothingSent();
})->with([
    'a catalog nobody reads' => [[['source' => 'letterboxd', 'id' => 'the-matrix', 'type' => 'movie']], 'ids.0.source'],
    'a season, numbered inside its show' => [[['source' => 'imdb', 'id' => 'tt0944947', 'type' => 'season']], 'ids.0.type'],
    'more than one call takes' => [array_fill(0, LookupIdsRequest::MAX_IDS + 1, ['source' => 'imdb', 'id' => 'tt0133093', 'type' => 'movie']), 'ids'],
]);

test('ids are charged one by one against a budget of their own', function () {
    config(['tracker.rate_limits.provider_pages' => 2]);
    Http::fake(['*/find/*' => Http::response(['movie_results' => []])]);
    apiUser(['read']);
    $three = array_map(fn (int $n): array => ['source' => 'imdb', 'id' => "tt000000{$n}", 'type' => 'movie'], [1, 2, 3]);

    lookupIds($three)->assertTooManyRequests();
    lookupIds(array_slice($three, 0, 2))->assertOk();
});

test('a token without read is refused', function () {
    apiUser([]);

    lookupIds([['source' => 'imdb', 'id' => 'tt0133093', 'type' => 'movie']])->assertForbidden();
});
