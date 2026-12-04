<?php

use App\Catalog\ProviderBusy;
use App\Catalog\ProviderCacheContext;
use App\Catalog\Wikidata\WikidataClient;
use App\Support\ExternalServiceException;
use Illuminate\Support\Facades\Http;

test('a question Wikidata failed stays a failure for a while, not an empty answer, and is not asked again', function () {
    $failing = true;
    Http::fake(function () use (&$failing) {
        return $failing ? Http::response([], 503) : Http::response(['results' => ['bindings' => [['a' => ['type' => 'literal', 'value' => 'x']]]]]);
    });
    $client = app(WikidataClient::class);
    $sparql = 'SELECT ?a WHERE { }';

    expect(fn () => $client->select($sparql))->toThrow(ExternalServiceException::class);
    $asked = count(Http::recorded());

    // Read as an empty answer, a failure would be kept by whoever asked: a title's relations wiped.
    expect(fn () => $client->select($sparql))->toThrow(ExternalServiceException::class)
        ->and(Http::recorded())->toHaveCount($asked);

    $failing = false;
    $this->travel(config()->integer('tracker.wikidata.cache.failure') + 1)->seconds();

    expect($client->select($sparql))->toHaveCount(1);
});

test('a limit is no failure: asked again after the wait, the question is answered', function () {
    $answers = 0;
    Http::fake(function () use (&$answers) {
        return $answers++ === 0
            ? Http::response([], 429, ['Retry-After' => '5'])
            : Http::response(['results' => ['bindings' => [['a' => ['type' => 'literal', 'value' => 'x']]]]]);
    });
    $client = app(WikidataClient::class);

    expect(fn () => $client->select('SELECT ?a WHERE { }'))->toThrow(ProviderBusy::class)
        ->and($client->select('SELECT ?a WHERE { }'))->toHaveCount(1);
});

test('a manual refresh that fails keeps the answer already held for everyone else', function () {
    $failing = false;
    Http::fake(function () use (&$failing) {
        return $failing ? Http::response([], 503) : Http::response(['results' => ['bindings' => [['a' => ['type' => 'literal', 'value' => 'x']]]]]);
    });
    $client = app(WikidataClient::class);
    $sparql = 'SELECT ?a WHERE { }';

    expect($client->select($sparql))->toHaveCount(1);

    $failing = true;

    expect(fn () => app(ProviderCacheContext::class)->fresh(fn () => $client->select($sparql)))->toThrow(ExternalServiceException::class)
        ->and($client->select($sparql))->toHaveCount(1);
});

test('asking again within the window does not stretch it', function () {
    $failing = true;
    Http::fake(function () use (&$failing) {
        return $failing ? Http::response([], 503) : Http::response(['results' => ['bindings' => []]]);
    });
    $client = app(WikidataClient::class);
    $sparql = 'SELECT ?a WHERE { }';
    $window = config()->integer('tracker.wikidata.cache.failure');

    expect(fn () => $client->select($sparql))->toThrow(ExternalServiceException::class);

    $this->travel($window - 1)->seconds();
    expect(fn () => $client->select($sparql))->toThrow(ExternalServiceException::class);

    $failing = false;
    $this->travel(2)->seconds();

    expect($client->select($sparql))->toBe([]);
});
