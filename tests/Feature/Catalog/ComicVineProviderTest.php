<?php

use App\Catalog\ItemNotFoundException;
use App\Catalog\MatureContent;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderBusy;
use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderException;
use App\Catalog\ProviderRegistry;
use App\Catalog\ProviderRejected;
use App\Catalog\Providers\ComicVine\ComicVineClient;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use App\Models\MediaItem;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function comicVineProvider(): ComicVineProvider
{
    return app(ComicVineProvider::class);
}

test('the comics module does not exist without a ComicVine key', function () {
    expect(app(MediaTypeRegistry::class)->has('comic'))->toBeFalse()
        ->and(fn () => app(ProviderRegistry::class)->get('comicvine'))->toThrow(InvalidArgumentException::class);
});

test('the comic type registers once the ComicVine key is configured', function () {
    enableComicsModule();

    $definition = app(MediaTypeRegistry::class)->get('comic');

    $part = app(MediaTypeRegistry::class)->get('issue');

    expect($definition->playable)->toBeFalse()
        ->and($definition->childType)->toBe('issue')
        ->and($part->playable)->toBeTrue()
        ->and($part->parentType)->toBe('comic')
        ->and($part->searchable)->toBeFalse()
        ->and($definition->searchable)->toBeTrue()
        ->and($definition->isRoot())->toBeTrue()
        ->and($definition->userStatus)->toBeTrue()
        ->and($definition->progressUnit?->value)->toBe('issues')
        ->and($definition->provider)->toBe('comicvine');
});

test('search maps volume summaries and drops coverless hits', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/api/search/*' => Http::response(jsonFixture('comicvine/search'))]);

    $results = comicVineProvider()->search('sandman', 'en', MatureContent::Suggestive);

    expect($results)->toHaveCount(2)
        ->and($results[0]->type)->toBe('comic')
        ->and($results[0]->ref)->toBe('4207')
        ->and($results[0]->title)->toBe('The Sandman')
        ->and($results[0]->year)->toBe(1989)
        ->and($results[0]->posterPath)->toBe('https://comicvine.gamespot.com/a/uploads/scale_large/sandman.jpg')
        // ComicVine serves no community ratings.
        ->and($results[0]->communityRating)->toBeNull()
        ->and($results[0]->extra['issues'])->toBe(75)
        ->and($results[0]->progressTotal)->toBe(75)
        ->and($results[0]->extra['publisher'])->toBe('Vertigo');
});

test('volume details map ComicVine fields to the shared shape', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/api/volume/4050-4207/*' => Http::response(jsonFixture('comicvine/volume'))]);

    $comic = comicVineProvider()->details('comic', '4207', 'en');

    expect($comic->summary->title)->toBe('The Sandman')
        ->and($comic->summary->year)->toBe(1989)
        ->and($comic->tagline)->toBe('The Lord of Dreams learns one must change or die.')
        // Descriptions are rich HTML — stripped before display.
        ->and($comic->overview)->toBe("Neil Gaiman's magnum opus about the king of stories.")
        ->and($comic->extra['creators'])->toBe(['Neil Gaiman', 'Dave McKean'])
        ->and($comic->extra['publisher'])->toBe('Vertigo')
        ->and($comic->extra['issues'])->toBe(75)
        ->and($comic->summary->progressTotal)->toBe(75)
        ->and($comic->externalLinks['comicvine'])->toBe('https://comicvine.gamespot.com/the-sandman/4050-4207/')
        ->and($comic->posters)->toBe(['https://comicvine.gamespot.com/a/uploads/scale_large/sandman.jpg'])
        // Comics have no runtime — issues are the progress unit, and issue
        // totals must never leak into time statistics via runtime.
        ->and($comic->runtime)->toBeNull();
});

test('unknown volume refs raise the not-found exception', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/*' => Http::response(jsonFixture('comicvine/not-found'))]);

    expect(fn () => comicVineProvider()->details('comic', '424242', 'en'))
        ->toThrow(ItemNotFoundException::class);
});

test('a volume ComicVine no longer has is asked about once per not-found window', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/*' => Http::response(jsonFixture('comicvine/not-found'))]);

    $ask = fn () => rescue(fn () => comicVineProvider()->details('comic', '424242', 'en'), report: false);

    $ask();
    $ask();
    Http::assertSentCount(1);

    $this->travel(config()->integer('tracker.comicvine.cache.not_found') + 1)->seconds();
    $ask();
    Http::assertSentCount(2);
});

test('a cover prefers the card-sized scale over the print original', function () {
    enableComicsModule();
    $volume = jsonFixture('comicvine/volume');
    $volume['results']['image'] = ['medium_url' => 'https://comicvine.example/medium.jpg', 'original_url' => 'https://comicvine.example/original.jpg'];
    Http::fake(['comicvine.gamespot.com/*' => Http::response($volume)]);

    expect(comicVineProvider()->details('comic', '4207', 'en')->summary->posterPath)->toBe('https://comicvine.example/medium.jpg');
});

test('a wrong key is a refusal, not an outage', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/*' => Http::response(['error' => 'Invalid API Key', 'status_code' => 100, 'results' => []])]);

    expect(fn () => comicVineProvider()->search('sandman', 'en', MatureContent::Suggestive))
        ->toThrow(ProviderRejected::class);
});

test('an unknown code surfaces as a provider failure', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/*' => Http::response(['error' => 'Nope', 'status_code' => 999, 'results' => []])]);

    expect(fn () => comicVineProvider()->search('sandman', 'en', MatureContent::Suggestive))
        ->toThrow(ProviderException::class);
});

test('the rate limit asks to be waited out for the hour', function () {
    enableComicsModule();
    Http::fake(['comicvine.gamespot.com/*' => Http::response(['error' => 'Rate limit exceeded', 'status_code' => 107, 'results' => []])]);

    try {
        comicVineProvider()->search('sandman', 'en', MatureContent::Suggestive);
        $this->fail('The rate limit went unnoticed.');
    } catch (ProviderBusy $busy) {
        expect($busy->retryAfterSeconds)->toBe(ComicVineClient::BUDGET_WINDOW_SECONDS);
    }
});

test('a spent hourly budget names when the next request is welcome', function () {
    enableComicsModule();
    Http::fake();
    bookRateWindow(ComicVineClient::HOURLY_BUDGET, ComicVineClient::RATE_LIMIT_PER_HOUR, ComicVineClient::BUDGET_WINDOW_SECONDS, ComicVineClient::RATE_LIMIT_PER_HOUR);
    $this->travel(20)->minutes();

    try {
        comicVineProvider()->search('sandman', 'en', MatureContent::Suggestive);
        $this->fail('The spent budget went unnoticed.');
    } catch (ProviderBusy $busy) {
        expect($busy->retryAfterSeconds)->toBe(ComicVineClient::BUDGET_WINDOW_SECONDS - 20 * 60);
    }

    Http::assertNothingSent();
});

function comicVineIssueIndex(array $ids): array
{
    return ['status_code' => 1, 'results' => [
        'id' => 42,
        'count_of_issues' => count($ids),
        'issues' => array_map(fn (int $id): array => ['id' => $id, 'issue_number' => (string) $id], $ids),
    ]];
}

test('the first twenty cards and the last card see all twenty one future sale dates', function () {
    enableComicsModule();
    Http::fake([
        '*/volume/*' => Http::response(comicVineIssueIndex(range(1, 21))),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => array_map(fn (int $id): array => [
            'id' => $id, 'volume' => ['id' => 42], 'store_date' => '2099-01-01', 'cover_date' => '2099-02-01',
        ], range(21, 1))]),
    ]);

    $provider = comicVineProvider();
    expect($provider->datedIndex('42'))->toBe([]);
    Http::assertNothingSent();

    $index = $provider->issueIndex('42');
    $first = $provider->issueCards('42', array_slice($index, 0, 20));
    $dates = array_column($provider->datedIndex('42'), 'releaseDate');
    expect($dates)->toBe(array_fill(0, 21, '2099-01-01'))
        ->and($first)->toHaveCount(20)
        ->and($first[0]->issueNumber)->toBe('1')
        ->and($first[0]->publication->saleDate)->toBe('2099-01-01')
        ->and($first[0]->wireExtra()['coverDate'])->toBe('2099-02-01');

    app()->forgetScopedInstances();
    $second = comicVineProvider();
    expect($second->issueCards('42', array_slice($second->issueIndex('42'), 20)))->toHaveCount(1)
        ->and(array_column($second->datedIndex('42'), 'releaseDate'))->toBe($dates)
        ->and(MediaItem::query()->count())->toBe(0);
    Http::assertSentCount(2);
});

test('a large volume uses only the requested batches and details and drops ids removed on refresh', function () {
    enableComicsModule();
    Http::fake([
        '*/volume/*' => Http::sequence()
            ->push(comicVineIssueIndex(range(1, 716)))
            ->push(comicVineIssueIndex(range(2, 717))),
        '*/issues/*' => Http::sequence()
            ->push(['status_code' => 1, 'results' => [
                ['id' => 1, 'volume' => ['id' => 42], 'store_date' => '2099-01-01'],
                ['id' => 2, 'volume' => ['id' => 43], 'store_date' => '2099-01-02'],
                ['id' => 3, 'volume' => ['id' => 42], 'store_date' => '2099-02-30', 'cover_date' => '2099-01-03'],
            ]])
            ->push(['status_code' => 1, 'results' => [
                ['id' => 716, 'volume' => ['id' => 42], 'cover_date' => '2099-04-04'],
            ]]),
        '*/issue/4000-300/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 300, 'volume' => ['id' => 42], 'store_date' => '2099-03-03',
        ]]),
    ]);
    $provider = comicVineProvider();
    $index = $provider->issueIndex('42');
    $provider->issueCards('42', [$index[0]]);
    $provider->issueCards('42', [$index[715]]);
    $provider->details('issue', '42:300', 'en');
    app()->forgetScopedInstances();
    $provider = comicVineProvider();
    $reads = [];
    Event::listen([RetrievingManyKeys::class, RetrievingKey::class], function (RetrievingManyKeys|RetrievingKey $event) use (&$reads): void {
        $reads[] = $event instanceof RetrievingManyKeys ? count($event->keys) : 1;
    });
    $dated = $provider->datedIndex('42');
    // Only the index and its compact card cache, regardless of the volume size.
    expect($reads)->toBe([1, 1]);
    expect($dated)->toHaveCount(716)
        ->and(array_filter(array_column($dated, 'releaseDate', 'id')))->toBe([
            1 => '2099-01-01', 3 => '2099-01-03', 300 => '2099-03-03', 716 => '2099-04-04',
        ]);
    Http::assertSentCount(4);

    app(ProviderCacheContext::class)->fresh(fn () => $provider->issueIndex('42'));
    $refreshed = $provider->datedIndex('42');
    expect($refreshed)->toHaveCount(716)
        ->and($refreshed[0]->id)->toBe('2')
        ->and($refreshed[715]->id)->toBe('717')
        ->and(array_filter(array_column($refreshed, 'releaseDate', 'id')))->toBe([
            3 => '2099-01-03', 300 => '2099-03-03', 716 => '2099-04-04',
        ]);
    Http::assertSentCount(5);
});

test('the reading order and known dates survive a disabled response cache within one request', function (array $settings) {
    enableComicsModule();
    config($settings);
    Http::fake([
        '*/volume/*' => Http::sequence()->push(comicVineIssueIndex([1, 2]))->push(comicVineIssueIndex([1, 3])),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 1, 'volume' => ['id' => 42], 'cover_date' => '2099-01-01'],
        ]]),
        '*/issue/4000-2/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 2, 'volume' => ['id' => 42], 'store_date' => '2099-01-02',
        ]]),
    ]);
    $provider = comicVineProvider();
    $provider->details('comic', '42', 'en');
    $provider->issueCards('42', $provider->issueIndex('42'));
    $provider->details('issue', '42:2', 'en');

    expect(array_column(comicVineProvider()->datedIndex('42'), 'releaseDate'))->toBe(['2099-01-01', '2099-01-02']);
    Http::assertSentCount(3);
    app(ProviderCacheContext::class)->fresh(fn () => $provider->issueIndex('42'));
    expect(array_column($provider->datedIndex('42'), 'id'))->toBe(['1', '3']);
    app()->forgetScopedInstances();
    expect(comicVineProvider()->datedIndex('42'))->toBe([]);
    Http::assertSentCount(4);
})->with([
    'zero ttl' => [['tracker.comicvine.cache.details' => 0]],
    'null store' => [['cache.default' => 'null', 'cache.stores.null' => ['driver' => 'null']]],
]);

test('opening another issue or a cached detail does not extend an earlier sale date', function () {
    enableComicsModule();
    $ttl = 60;
    config(['tracker.comicvine.cache.details' => $ttl]);
    Http::fake([
        '*/volume/*' => Http::response(comicVineIssueIndex([1, 2])),
        '*/issue/4000-1/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 1, 'volume' => ['id' => 42], 'store_date' => '2099-01-01',
        ]]),
        '*/issue/4000-2/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 2, 'volume' => ['id' => 42], 'store_date' => '2099-01-02',
        ]]),
    ]);
    $provider = comicVineProvider();
    $provider->details('issue', '42:1', 'en');
    $this->travel($ttl - 10)->seconds();
    $provider->details('issue', '42:1', 'en');
    $provider->details('issue', '42:2', 'en');
    expect(array_column($provider->datedIndex('42'), 'releaseDate'))->toBe(['2099-01-01', '2099-01-02']);

    $this->travel(11)->seconds();
    app()->forgetScopedInstances();
    $provider = comicVineProvider();
    $provider->issueIndex('42');
    expect(array_column($provider->datedIndex('42'), 'releaseDate'))->toBe([null, '2099-01-02']);
    Http::assertSentCount(4);
});

test('only a reliable volume index can establish that an issue is missing', function (array $volume, string $failure) {
    enableComicsModule();
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 42, ...$volume]])]);

    expect(fn () => comicVineProvider()->details('issue', '42:3', 'en'))->toThrow($failure);
    Http::assertSentCount(1);
})->with([
    'index omitted' => [['count_of_issues' => 1], ProviderException::class],
    'count omitted' => [['issues' => []], ProviderException::class],
    'duplicate ids' => [comicVineIssueIndex([1, 1])['results'], ProviderException::class],
    'complete' => [comicVineIssueIndex([1, 2])['results'], ItemNotFoundException::class],
    'empty' => [comicVineIssueIndex([])['results'], ItemNotFoundException::class],
]);

test('the index used for the current page can expire while waiting for the covers', function () {
    enableComicsModule();
    $ttl = 60;
    config(['tracker.comicvine.cache.details' => $ttl]);
    Http::fake([
        '*/volume/*' => Http::response(comicVineIssueIndex([1])),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 1, 'volume' => ['id' => 42], 'store_date' => '2099-01-01'],
        ]]),
    ]);
    $provider = comicVineProvider();
    $index = $provider->issueIndex('42');
    $this->travel($ttl + 1)->seconds();
    $provider->issueCards('42', $index);
    expect(array_column($provider->datedIndex('42'), 'releaseDate'))->toBe(['2099-01-01']);
    app()->forgetScopedInstances();
    expect(comicVineProvider()->datedIndex('42'))->toBe([]);
    Http::assertSentCount(2);
});

test('one cover request supplies a visible range scattered across multiple provider pages', function (int $status) {
    enableComicsModule();
    Http::fake([
        '*/volume/*' => Http::response(comicVineIssueIndex(range(1, 303))),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 303, 'volume' => ['id' => 42], 'store_date' => '2025-03-01'],
            ['id' => 101, 'volume' => ['id' => 43], 'store_date' => '2025-01-02'],
            ['id' => 1, 'volume' => ['id' => 42], 'store_date' => '2025-01-01'],
        ]], $status),
    ]);
    $provider = comicVineProvider();
    $index = $provider->issueIndex('42');
    $cards = $provider->issueCards('42', [$index[0], $index[100], $index[302]]);
    expect(array_column($cards, 'ref'))->toBe(['42:1', '42:101', '42:303'])
        ->and(array_column($cards, 'releaseDate'))->toBe($status === 200 ? ['2025-01-01', null, '2025-03-01'] : [null, null, null]);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => ($request['filter'] ?? null) === 'id:1|101|303');
})->with([200, 503]);
