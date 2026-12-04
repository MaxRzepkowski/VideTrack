<?php

use App\Actions\Library\RateItem;
use App\Models\MediaItem;
use App\Models\MediaList;
use Illuminate\Support\Facades\Http;

/*
 * A collection's parts through the API: read from its provider, each with the
 * caller's state, without the list its page keeps.
 */

test("a film saga's parts come in release order, each with the caller's state", function () {
    Http::fake(['*/collection/2344*' => Http::response(tmdbCollection())]);
    $user = apiUser(['read']);
    app(RateItem::class)->execute($user, MediaItem::factory()->movie()->create(['provider_ref' => '603']), 9);

    $response = $this->getJson('/api/v1/collections/tmdb/2344')
        ->assertOk()
        ->assertJsonPath('data.provider', 'tmdb')
        ->assertJsonPath('data.ref', '2344')
        ->assertJsonPath('data.name', 'The Matrix Collection')
        ->assertJsonPath('data.overview', 'The saga of Neo.')
        ->assertJsonPath('data.parts.0.state.rating', 9);

    expect(array_column($response->json('data.parts'), 'ref'))->toBe(['603', '604', '605'])
        ->and($response->json('data.posterUrl'))->toStartWith('https://');
});

test("a book series' main volumes come in its numbering", function () {
    enableBooksModule();
    fakeHardcoverSeries(jsonFixture('hardcover/series'));
    apiUser(['read']);

    $response = $this->getJson('/api/v1/collections/hardcover/127396')->assertOk()->assertJsonPath('data.name', 'Middle Earth');

    expect(array_column($response->json('data.parts'), 'title'))
        ->toBe(['The Silmarillion', 'The Hobbit, or There and Back Again', 'The Fellowship of the Ring', 'The Two Towers']);
});

test('reading a collection keeps no list of it, as its page does', function () {
    Http::fake(['*/collection/2344*' => Http::response(tmdbCollection())]);
    apiUser(['read']);

    $this->getJson('/api/v1/collections/tmdb/2344')->assertOk();

    expect(MediaList::query()->collections()->exists())->toBeFalse()
        ->and(MediaItem::query()->exists())->toBeFalse();
});

test('a collection nothing here serves is not found, one its catalogue cannot give is unavailable', function () {
    Http::fake(['*/collection/2344*' => Http::response([], 500), '*/collection/1*' => Http::response([], 404)]);
    apiUser(['read']);

    $this->getJson('/api/v1/collections/nope/2344')->assertNotFound();
    $this->getJson('/api/v1/collections/tmdb/1')->assertNotFound();
    $this->getJson('/api/v1/collections/tmdb/2344')->assertServiceUnavailable();
});

test('a token without read is refused', function () {
    apiUser([]);

    $this->getJson('/api/v1/collections/tmdb/2344')->assertForbidden();
});
