<?php

use App\Actions\Library\CreateList;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Library\ListAddOutcome;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/*
 * A map with nothing in it goes out as `{}`, the object the API's document
 * promises. Read from the body itself: decoded into arrays, `{}` and `[]`
 * are the same.
 */

beforeEach(function () {
    $this->user = apiUser();
});

test("a season's links, which no catalog gives", function () {
    Http::fake([
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => Http::response(jsonFixture('tmdb/tv')),
        ...providerDictionaryFakes(),
    ]);

    $response = $this->getJson(route('api.v1.media.show', ['type' => 'season', 'ref' => '1399:1']))->assertOk();

    expect(json_decode($response->content())->data->externalLinks)->toEqual(new stdClass);
});

test("a card's extras", function () {
    $list = app(CreateList::class)->execute($this->user, 'Marvel');
    $film = MediaItem::factory()->movie()->create(['runtime' => null, 'metadata' => null]);

    $response = $this->putJson(route('api.v1.media.lists.attach', ['type' => 'movie', 'ref' => $film->provider_ref, 'list' => $list]))->assertOk();

    expect(json_decode($response->content())->data->extra)->toEqual(new stdClass);
});

test("a card's extras in the statistics", function () {
    $film = MediaItem::factory()->movie()->create(['runtime' => null, 'metadata' => null]);
    app(MarkWatched::class)->execute($this->user, $film, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
    app(RateItem::class)->execute($this->user, $film, 80);

    $response = $this->getJson(route('api.v1.statistics.show', ['section' => 'ratings', 'period' => 'all']))->assertOk();

    expect($response->content())->not->toContain('"extra":[]')->toContain('"extra":{}');
});

test('the states of a call that put nothing on the list', function () {
    Http::fake(['api.themoviedb.org/3/movie/404*' => Http::response([], 404)]);
    $list = app(CreateList::class)->execute($this->user, 'Marvel');

    $response = $this->postJson(route('api.v1.lists.items.store', $list), ['items' => [['type' => 'movie', 'ref' => '404']]])
        ->assertOk()
        ->assertJsonPath('data.0.outcome', ListAddOutcome::NotFound->value);

    expect(json_decode($response->content())->states)->toEqual(new stdClass);
});

test('the days of a year nothing was finished in, worked out and read back alike', function () {
    $days = fn (): mixed => json_decode($this->getJson(route('api.v1.statistics.show', ['section' => 'activity', 'period' => 2020]))->assertOk()->content())->data->days;

    expect($days())->toEqual(new stdClass)
        ->and($days())->toEqual(new stdClass);
});
