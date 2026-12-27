<?php

use App\Actions\Media\SyncAirSchedule;
use App\Catalog\ItemMetadata;
use App\Catalog\ProviderException;
use App\Catalog\Providers\Tvmaze\TvmazeClient;
use App\Catalog\TitleStore;
use App\Events\Media\EpisodesRetimed;
use App\Models\MediaItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

test('backfills episode air times only when tvmaze reports a real airtime', function () {
    $show = MediaItem::factory()->show()->create(['metadata' => ['tvdbId' => 12345]]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $e1 = MediaItem::factory()->episode($season, 1, '2026-07-20')->create();
    $e2 = MediaItem::factory()->episode($season, 2, '2026-07-27')->create();
    $e3 = MediaItem::factory()->episode($season, 3, '2026-08-03')->create();

    Http::fake([
        'api.tvmaze.com/lookup/shows*' => Http::response(['id' => 999, 'name' => 'Test']),
        'api.tvmaze.com/shows/999/episodes' => Http::response([
            ['season' => 1, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2026-07-20T01:00:00+00:00'],
            // Empty airtime = streaming placeholder (noon UTC) — never stored.
            ['season' => 1, 'number' => 2, 'airtime' => '', 'airstamp' => '2026-07-27T12:00:00+00:00'],
            ['season' => 1, 'number' => 3, 'airtime' => '21:00', 'airstamp' => '2026-08-03T01:00:00+00:00'],
        ]),
    ]);

    app(SyncAirSchedule::class)->execute($show);

    expect($e1->refresh()->release_time?->toIso8601String())->toBe('2026-07-20T01:00:00+00:00')
        ->and($e2->refresh()->release_time)->toBeNull()
        ->and($e3->refresh()->release_time?->toIso8601String())->toBe('2026-08-03T01:00:00+00:00')
        ->and(ItemMetadata::fromStored($show->refresh()->metadata)->module('tvmazeId'))->toBe(999);
});

test('an air time tvmaze gives in UTC is kept on the instance\'s clock', function () {
    instanceTimezone('Europe/Warsaw');
    $show = MediaItem::factory()->show()->create(['metadata' => ['tvdbId' => 12345]]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $episode = MediaItem::factory()->episode($season, 1, '2026-07-20')->create();

    Http::fake([
        'api.tvmaze.com/lookup/shows*' => Http::response(['id' => 999, 'name' => 'Test']),
        'api.tvmaze.com/shows/999/episodes' => Http::response([
            ['season' => 1, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2026-07-20T01:00:00+00:00'],
        ]),
    ]);

    app(SyncAirSchedule::class)->execute($show);

    expect(DB::table('media_items')->where('id', $episode->id)->value('release_time'))->toBe('2026-07-20 03:00:00');
});

test('a special takes the time of its own season, and a part outside every season none', function () {
    $show = MediaItem::factory()->show()->create(['metadata' => ['tvdbId' => 12345]]);
    $special = MediaItem::factory()->episode(MediaItem::factory()->season($show, 0)->create(), 1, '2026-07-20')->create();
    $first = MediaItem::factory()->episode(MediaItem::factory()->season($show, 1)->create(), 1, '2026-07-20')->create();
    $loose = MediaItem::factory()->episode($show, 1, '2026-07-20')->create();

    Http::fake([
        'api.tvmaze.com/lookup/shows*' => Http::response(['id' => 999, 'name' => 'Test']),
        'api.tvmaze.com/shows/999/episodes' => Http::response([
            ['season' => 0, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2026-07-20T01:00:00+00:00'],
        ]),
    ]);

    app(SyncAirSchedule::class)->execute($show);

    expect($special->refresh()->release_time)->not->toBeNull()
        ->and($first->refresh()->release_time)->toBeNull()
        ->and($loose->refresh()->release_time)->toBeNull();
});

test('resolves the tvmaze show by name search matched on premiere year', function () {
    $show = MediaItem::factory()->show()->create(['title' => 'Lucky', 'year' => 2026, 'metadata' => []]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $e1 = MediaItem::factory()->episode($season, 1, '2026-07-15')->create();

    Http::fake([
        'api.tvmaze.com/search/shows*' => Http::response([
            ['show' => ['id' => 777, 'premiered' => '2020-01-01']],
            ['show' => ['id' => 555, 'premiered' => '2026-03-01']],
        ]),
        'api.tvmaze.com/shows/555/episodes' => Http::response([
            ['season' => 1, 'number' => 1, 'airtime' => '20:00', 'airstamp' => '2026-07-15T18:00:00+00:00'],
        ]),
    ]);

    app(SyncAirSchedule::class)->execute($show);

    expect(ItemMetadata::fromStored($show->refresh()->metadata)->module('tvmazeId'))->toBe(555)
        ->and($e1->refresh()->release_time?->toIso8601String())->toBe('2026-07-15T18:00:00+00:00');
});

test('a cached tvmaze id skips the lookup on a later run', function () {
    $show = MediaItem::factory()->show()->create(['metadata' => ['modules' => ['tvmazeId' => 42]]]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $e1 = MediaItem::factory()->episode($season, 1, '2026-07-20')->create();

    Http::fake([
        'api.tvmaze.com/shows/42/episodes' => Http::response([
            ['season' => 1, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2026-07-20T01:00:00+00:00'],
        ]),
    ]);

    app(SyncAirSchedule::class)->execute($show);

    expect($e1->refresh()->release_time?->toIso8601String())->toBe('2026-07-20T01:00:00+00:00');

    // No lookup/search endpoint was faked, so any such call would have failed.
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/lookup/')
        || str_contains($request->url(), '/search/'));
});

test('a schedule is announced only when it moved an episode', function () {
    Event::fake([EpisodesRetimed::class]);
    $show = MediaItem::factory()->show()->create(['metadata' => ['modules' => ['tvmazeId' => 42]]]);
    MediaItem::factory()->episode(MediaItem::factory()->season($show, 1)->create(), 1, '2026-07-20')->create();
    Http::fake(['api.tvmaze.com/shows/42/episodes' => Http::response([
        ['season' => 1, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2026-07-20T01:00:00+00:00'],
    ])]);

    app(SyncAirSchedule::class)->execute($show);
    app(SyncAirSchedule::class)->execute($show);

    Event::assertDispatchedTimes(EpisodesRetimed::class, 1);
});

test('a show tvmaze does not know is remembered, not asked about on every run', function () {
    Http::fake(['api.tvmaze.com/lookup/shows*' => Http::response(null, 404)]);

    $client = app(TvmazeClient::class);

    expect($client->get('/lookup/shows', ['thetvdb' => 404404]))->toBeNull()
        ->and($client->get('/lookup/shows', ['thetvdb' => 404404]))->toBeNull()
        ->and($client->getCached('/lookup/shows', ['thetvdb' => 404404]))->toBeNull();

    Http::assertSentCount(1);
});

test('a refresh of the show keeps the tvmaze id the schedule remembered', function () {
    Http::fake([
        '*/tv/1399/season/0*' => Http::response(jsonFixture('tmdb/season0')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399/season/2*' => Http::response(jsonFixture('tmdb/season2')),
        '*/tv/1399*' => tmdbShowAnswer(),
        'api.tvmaze.com/lookup/shows*' => Http::response(['id' => 82, 'name' => 'Game of Thrones']),
        'api.tvmaze.com/search/shows*' => Http::response([['show' => ['id' => 82, 'premiered' => '2011-04-17']]]),
        'api.tvmaze.com/shows/82/episodes' => Http::response([]),
        ...providerDictionaryFakes(),
    ]);

    $persist = app(TitleStore::class);
    $show = $persist->persist('show', '1399', 'en');

    app(SyncAirSchedule::class)->execute($show);
    expect(ItemMetadata::fromStored($show->refresh()->metadata)->module('tvmazeId'))->toBe(82);

    Cache::flush();
    $persist->refresh($show, 'en');

    expect(ItemMetadata::fromStored($show->refresh()->metadata)->module('tvmazeId'))->toBe(82);
});

/** A show matched to TVmaze id 999, whose episode list answers with the given episodes. */
function tvmazeAnswers(array $episodes): MediaItem
{
    Http::fake([
        'api.tvmaze.com/lookup/shows*' => Http::response(['id' => 999, 'name' => 'Test']),
        'api.tvmaze.com/shows/999/episodes' => Http::response($episodes),
    ]);

    return MediaItem::factory()->show()->create(['metadata' => ['tvdbId' => 12345]]);
}

test('a slot from another season numbering stays off the episode and clears its old time', function () {
    // TVmaze files the show's second season as 2026, the provider as season 1 airing in March.
    $show = tvmazeAnswers([
        ['season' => 1, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2025-11-04T01:00:00+00:00'],
    ]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $episode = MediaItem::factory()->episode($season, 1, '2026-03-09')->create(['release_time' => '2025-11-04 01:00:00']);

    app(SyncAirSchedule::class)->execute($show);

    expect($episode->refresh()->release_time)->toBeNull();
});

test('an evening slot in New York, the next day in UTC, is kept', function () {
    $show = tvmazeAnswers([
        ['season' => 1, 'number' => 1, 'airtime' => '21:00', 'airstamp' => '2026-03-10T01:00:00+00:00'],
    ]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $episode = MediaItem::factory()->episode($season, 1, '2026-03-09')->create();

    app(SyncAirSchedule::class)->execute($show);

    expect($episode->refresh()->release_time?->toIso8601String())->toBe('2026-03-10T01:00:00+00:00');
});

test('a slot tvmaze took away clears the time, and an episode it does not list keeps its own', function () {
    $show = tvmazeAnswers([
        ['season' => 1, 'number' => 1, 'airtime' => '', 'airstamp' => '2026-03-09T12:00:00+00:00'],
    ]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $dropped = MediaItem::factory()->episode($season, 1, '2026-03-09')->create(['release_time' => '2026-03-10 01:00:00']);
    $unlisted = MediaItem::factory()->episode($season, 2, '2026-03-16')->create(['release_time' => '2026-03-17 01:00:00']);

    app(SyncAirSchedule::class)->execute($show);

    expect($dropped->refresh()->release_time)->toBeNull()
        ->and($unlisted->refresh()->release_time?->toIso8601String())->toBe('2026-03-17T01:00:00+00:00');
});

test('a special tvmaze lists without a number takes no slot of its own', function () {
    $show = tvmazeAnswers([
        ['season' => 1, 'number' => 0, 'airtime' => '21:00', 'airstamp' => '2026-03-10T01:00:00+00:00'],
        ['season' => 1, 'number' => null, 'airtime' => '', 'airstamp' => '2026-03-09T12:00:00+00:00'],
    ]);
    $season = MediaItem::factory()->season($show, 1)->create();
    $pilot = MediaItem::factory()->episode($season, 0, '2026-03-09')->create();

    app(SyncAirSchedule::class)->execute($show);

    expect($pilot->refresh()->release_time?->toIso8601String())->toBe('2026-03-10T01:00:00+00:00');
});

test('an answer that is no JSON is a failure, asked again the next time instead of remembered', function () {
    Http::fake(['api.tvmaze.com/*' => Http::sequence()
        ->push('<html>Down for maintenance</html>')
        ->push(['id' => 999])]);
    $client = app(TvmazeClient::class);

    expect(fn () => $client->get('/lookup/shows', ['thetvdb' => 1]))->toThrow(ProviderException::class)
        ->and($client->get('/lookup/shows', ['thetvdb' => 1]))->toBe(['id' => 999]);
});

test('a show TVmaze does not know is remembered as unknown', function () {
    Http::fake(['api.tvmaze.com/*' => Http::response(['name' => 'Not Found'], 404)]);
    $client = app(TvmazeClient::class);

    expect($client->get('/lookup/shows', ['thetvdb' => 1]))->toBeNull()
        ->and($client->get('/lookup/shows', ['thetvdb' => 1]))->toBeNull();

    Http::assertSentCount(1);
});
