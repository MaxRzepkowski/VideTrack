<?php

use App\Catalog\MediaKind;
use App\Catalog\Wikidata\ItemIds;
use App\Support\Payload;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('an item with two ids of one kind is named by the first, and what is not an item is never asked about', function () {
    Http::fake(['*' => Http::response(['results' => ['bindings' => [
        ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q20077375'], 'game' => ['type' => 'literal', 'value' => '7346']],
        ['item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q20077375'], 'game' => ['type' => 'literal', 'value' => '9999']],
    ]]])]);

    expect(app(ItemIds::class)->in(MediaKind::Game, 'igdb', ['Q20077375', 'not an item']))->toBe(['Q20077375' => '7346']);
    Http::assertSent(fn (Request $request): bool => ! str_contains(Payload::text($request->data(), 'query'), 'not an item'));
});

test("a comic is named by its Comic Vine volume, not by another of the site's numbers", function () {
    Http::fake(['*' => Http::response(wikidataIdsAnswer('comic', ['Q1' => '4005-1234', 'Q2' => '4050-18166']))]);

    expect(app(ItemIds::class)->in(MediaKind::Comic, 'comicvine', ['Q1', 'Q2']))->toBe(['Q2' => '18166']);
});

test('a kind Wikidata keeps no id of in the catalogue asks nothing', function () {
    Http::fake();

    expect(app(ItemIds::class)->in(MediaKind::Episode, 'tmdb', ['Q1']))->toBe([])
        ->and(app(ItemIds::class)->catalogueFor(MediaKind::Book, ['hardcover', 'goodreads']))->toBe('goodreads');
    Http::assertNothingSent();
});
