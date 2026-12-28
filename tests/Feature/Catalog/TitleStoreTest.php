<?php

use App\Actions\Media\RefreshTitle;
use App\Catalog\ItemMetadata;
use App\Catalog\ItemNotFoundException;
use App\Catalog\MediaItemSummaries;
use App\Catalog\TitleStore;
use App\Events\Media\PartsVanished;
use App\Events\Media\TitleRefreshed;
use App\Models\MediaItem;
use App\Models\Play;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

function titleStore(): TitleStore
{
    return app(TitleStore::class);
}

function fakeShowTree(): void
{
    Http::fake([
        '*/tv/1399/season/0*' => Http::response(jsonFixture('tmdb/season0')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399/season/2*' => Http::response(jsonFixture('tmdb/season2')),
        '*/tv/1399*' => tmdbShowAnswer(),
    ]);
}

test('a movie persists standalone with details mapped to columns', function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);

    $item = titleStore()->persist('movie', '603', 'en');

    expect($item->type)->toBe('movie')
        ->and($item->provider_ref)->toBe('603')
        ->and($item->parent_id)->toBeNull()
        ->and($item->title)->toBe('The Matrix')
        ->and($item->runtime)->not->toBeNull()
        ->and($item->metadata)->toHaveKey('genres');

    expect(MediaItem::count())->toBe(1);
});

test('a movie denormalises the earlier of its digital and disc dates', function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);

    $item = titleStore()->persist('movie', '603', 'en');

    // Fixture: digital 1999-08-15 (RO), disc 1999-11-02 (US). The column is
    // what the calendar filters a range on; the rows stay in metadata.
    expect($item->home_release_date?->toDateString())->toBe('1999-08-15')
        ->and(ItemMetadata::fromStored($item->metadata)->homeReleaseDate())->toBe('1999-08-15');
});

test('a movie with only a disc date falls back to it', function () {
    $data = jsonFixture('tmdb/movie');

    // Coyote vs. Acme's shape: TMDB knows the disc release and no digital one.
    foreach ($data['release_dates']['results'] as $i => $region) {
        $data['release_dates']['results'][$i]['release_dates'] = array_values(array_filter(
            $region['release_dates'],
            fn (array $entry): bool => $entry['type'] !== 4,
        ));
    }

    Http::fake(['*/movie/603*' => Http::response($data), ...providerDictionaryFakes()]);

    expect(titleStore()->persist('movie', '603', 'en')->home_release_date?->toDateString())->toBe('1999-11-02');
});

test('a title with no home release leaves the column null', function () {
    Http::fake(providerDictionaryFakes());

    fakeShowTree();

    expect(titleStore()->persist('show', '1399', 'en')->home_release_date)->toBeNull();
});

test('interacting with an episode persists the full show tree', function () {
    Http::fake(providerDictionaryFakes());

    fakeShowTree();

    $item = titleStore()->persist('episode', '1399:2:1', 'en');

    expect($item->type)->toBe('episode')
        ->and($item->provider_ref)->toBe('1399:2:1')
        ->and($item->number)->toBe(1)
        ->and($item->release_date?->toDateString())->toBe('2012-04-01');

    $show = MediaItem::where(['type' => 'show', 'provider_ref' => '1399'])->firstOrFail();

    expect(MediaItem::where('type', 'season')->where('parent_id', $show->id)->count())->toBe(3)
        ->and(MediaItem::where('type', 'episode')->count())->toBe(6);

    $season = MediaItem::where(['type' => 'season', 'provider_ref' => '1399:2'])->firstOrFail();

    expect($item->parent_id)->toBe($season->id)
        ->and($season->parent_id)->toBe($show->id)
        ->and($season->number)->toBe(2);
});

test('a provider id belongs to its part and stays off the public card', function () {
    $season = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season);
    $episode = titleStore()->persist('episode', '1399:1:1', 'en');

    expect($episode->source_id)->toBe('63056')
        ->and(MediaItemSummaries::summary($episode)->sourceId)->toBe('63056')
        ->and(titleStore()->stored('season', '1399:1')?->source_id)->toBe('3627')
        ->and(titleStore()->stored('show', '1399')?->source_id)->toBeNull();
    $specials = tmdbProvider()->details('season', '1399:0', 'en');
    expect($specials->summary->sourceId)->toBe(titleStore()->stored('season', '1399:0')?->source_id);
    $details = tmdbProvider()->details('season', '1399:1', 'en');
    expect($details->children[0]->jsonSerialize())->not->toHaveKey('sourceId');
});

test('a first refresh identifies unchanged parts but never gives a replacement the original play', function () {
    $season = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season);
    $show = titleStore()->persist('show', '1399', 'en');
    $old = episodeOf($show, 1, 2);
    $user = apiUser();
    $this->postJson(route('api.v1.media.plays.store', ['type' => 'episode', 'ref' => $old->provider_ref]), ['watched_at' => 'now'])
        ->assertCreated();
    MediaItem::query()->update(['source_id' => null]);
    $season['episodes'][1]['id'] = 99999;
    $season['episodes'][1]['name'] = 'A different episode';

    foreach (range(1, 2) as $refresh) {
        Cache::flush();
        titleStore()->refresh($show, 'en');
    }

    $watched = Play::query()->where('user_id', $user->id)->sole()->mediaItem;
    expect(seasonOf($show, 1)->source_id)->toBe('3627')
        ->and(episodeOf($show, 1, 1)->source_id)->toBe('63056')
        ->and($watched->id)->toBe($old->id)
        ->and($watched->source_id)->toBeNull()
        ->and($watched->title)->toBe($old->title);
});

test('a missing or invalid episode id does not erase an identity or invent one', function (mixed $missing) {
    $season = jsonFixture('tmdb/season');
    $season['episodes'][1]['id'] = $missing;
    fakeShowWithSeason1($season);
    $show = titleStore()->persist('show', '1399', 'en');
    $season['episodes'][0]['id'] = $missing;
    Cache::flush();

    titleStore()->refresh($show, 'en');

    expect(episodeOf($show, 1, 1)->source_id)->toBe('63056')
        ->and(episodeOf($show, 1, 2)->source_id)->toBeNull();
})->with([null, 0, -1, 'invalid']);

test('an already persisted item short-circuits without provider calls', function () {
    Http::fake(providerDictionaryFakes());

    fakeShowTree();

    titleStore()->persist('season', '1399:1', 'en');

    Http::fake();

    $item = titleStore()->persist('episode', '1399:1:2', 'en');

    expect($item->type)->toBe('episode');
    Http::assertNothingSent();
});

test('a ref the provider does not list throws item not found', function () {
    Http::fake(providerDictionaryFakes());

    fakeShowTree();

    titleStore()->persist('episode', '1399:2:99', 'en');
})->throws(ItemNotFoundException::class);

test('re-running a persist refreshes rows instead of duplicating them', function () {
    Http::fake(providerDictionaryFakes());

    fakeShowTree();

    titleStore()->persist('show', '1399', 'en');
    MediaItem::query()->update(['refreshed_at' => now()->subDay()]);

    titleStore()->persist('season', '1399:1', 'en');

    expect(MediaItem::where('type', 'show')->count())->toBe(1)
        ->and(MediaItem::where('type', 'episode')->count())->toBe(6);
});

test('every level of a persisted tree carries its total runtime', function () {
    Http::fake(providerDictionaryFakes());

    fakeShowTree();

    titleStore()->persist('show', '1399', 'en');

    $show = MediaItem::where(['type' => 'show', 'provider_ref' => '1399'])->firstOrFail();
    $specials = MediaItem::where(['type' => 'season', 'provider_ref' => '1399:0'])->firstOrFail();
    $season = MediaItem::where(['type' => 'season', 'provider_ref' => '1399:1'])->firstOrFail();
    $episode = MediaItem::where(['type' => 'episode', 'provider_ref' => '1399:1:1'])->firstOrFail();

    // Every episode of every season summed — never the typical episode runtime
    // multiplied by the episode count. Specials (45 minutes here) sit outside
    // the show's total but keep one of their own.
    expect($show->total_runtime)->toBe(225)
        ->and($season->total_runtime)->toBe(118)
        ->and($specials->total_runtime)->toBe(45)
        ->and($episode->total_runtime)->toBe($episode->runtime);
});

test('a flat item totals its own runtime', function () {
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie')), ...providerDictionaryFakes()]);

    $movie = titleStore()->persist('movie', '603', 'en');

    expect($movie->total_runtime)->toBe($movie->runtime);
});

test('refreshing an unchanged show announces it without rewriting its rows', function () {
    Http::fake(providerDictionaryFakes());
    fakeShowTree();
    $show = titleStore()->persist('show', '1399', 'en');
    $this->travel(1)->day();
    Event::fake([TitleRefreshed::class]);

    $queries = queriesRunBy(fn () => titleStore()->refresh($show, 'en'));

    expect(array_filter($queries, fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'update "media_items"')))->toBeEmpty();
    Event::assertDispatchedOnce(TitleRefreshed::class);
    Event::assertDispatched(TitleRefreshed::class, fn (TitleRefreshed $event): bool => $event->itemId === $show->id);
});

function showAwaitingEpisodeReplacement(): MediaItem
{
    $season = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season);
    $show = titleStore()->persist('show', '1399', 'en');
    $season['episodes'][1] = array_replace($season['episodes'][1], [
        'id' => 99001,
        'episode_number' => 3,
        'name' => 'A different episode',
        'air_date' => '2011-05-01',
    ]);
    Cache::flush();

    return $show;
}

test('marking the season after a new episode counts only the episodes still listed', function (bool $refreshFirst) {
    $show = showAwaitingEpisodeReplacement();

    if ($refreshFirst) {
        app(RefreshTitle::class)->execute($show, 'en');
    }

    $user = apiUser();
    $this->postJson(route('api.v1.media.plays.store', ['type' => 'episode', 'ref' => '1399:1:3']), ['watched_at' => 'now'])
        ->assertCreated()->assertJsonPath('meta.created', 1);
    expect(titleStore()->stored('episode', '1399:1:2'))->toBeNull();
    $this->postJson(route('api.v1.media.plays.store', ['type' => 'season', 'ref' => '1399:1']), ['watched_at' => 'now'])
        ->assertCreated()->assertJsonPath('meta.created', 1);
    Cache::flush();
    app(RefreshTitle::class)->execute($show->refresh(), 'en');

    $plays = Play::query()->where('user_id', $user->id)->with('mediaItem')->get();
    expect($plays->pluck('mediaItem.provider_ref')->sort()->values()->all())->toBe(['1399:1:1', '1399:1:3']);
})->with(['refresh first' => true, 'log first' => false]);

test('a conflict while retiring a part rolls back the new episode and preserves the original error', function () {
    $show = showAwaitingEpisodeReplacement();
    $original = episodeOf($show, 1, 2);
    Event::listen(PartsVanished::class, fn () => $show->replicate()->save());

    expect(fn () => titleStore()->persist('episode', '1399:1:3', 'en'))->toThrow(UniqueConstraintViolationException::class);
    expect(titleStore()->stored('episode', '1399:1:2')?->id)->toBe($original->id)
        ->and(titleStore()->stored('episode', '1399:1:3'))->toBeNull();
});

test('a failed restore cannot claim a legacy row after the listing rolls back', function () {
    $show = showAwaitingEpisodeReplacement();
    $old = episodeOf($show, 1, 1);
    $old->update(['source_id' => null]);
    Event::listen(PartsVanished::class, fn () => $show->replicate()->save());

    expect(fn () => titleStore()->persist('episode', '1399:1:1', 'en', '99001'))
        ->toThrow(UniqueConstraintViolationException::class);
    expect($old->refresh()->source_id)->toBeNull()
        ->and(titleStore()->stored('episode', '1399:1:3'))->toBeNull();
});

test('an empty season cannot confirm a legacy position during a restore', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 1);
    $old->update(['source_id' => null]);
    $seasons[1]['episodes'] = [];
    Cache::flush();

    expect(fn () => titleStore()->persist('episode', '1399:1:1', 'en', '99001'))
        ->toThrow(ItemNotFoundException::class);
    expect($old->refresh()->gone_at)->toBeNull();
});

test('a successful listing without an episode id still allows a restore by number', function () {
    $season = jsonFixture('tmdb/season');
    unset($season['episodes'][0]['id']);
    fakeShowWithSeason1($season);

    $episode = titleStore()->persist('episode', '1399:1:1', 'en', '63056');
    expect($episode->source_id)->toBeNull()
        ->and($episode->provider_ref)->toBe('1399:1:1');
});

test('a refresh reads each level of the tree once, not each of its rows', function () {
    Http::fake(providerDictionaryFakes());
    fakeShowTree();

    $show = titleStore()->persist('show', '1399', 'en');
    $children = MediaItem::query()->whereIn('type', ['season', 'episode'])->count();

    $queries = queriesRunBy(fn () => titleStore()->refresh($show, 'en'));
    $lookups = count(array_filter($queries, fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select * from "media_items"') && str_contains($query->sql, '"provider_ref" = ?')));

    // Only the root is looked up on its own; three seasons and six episodes are not.
    expect($children)->toBe(9)
        ->and($lookups)->toBe(1);
});

test('a refresh that moves an episode away from its broadcast time drops the time, a date within a day keeps it', function () {
    Http::fake(providerDictionaryFakes());
    fakeShowTree();
    $show = titleStore()->persist('show', '1399', 'en');
    // Stored a week off the provider's 2011-04-17 with that day's slot; the next one a day off with a slot that still fits.
    $moved = episodeOf($show, 1, 1);
    $moved->update(['release_date' => '2011-04-24', 'release_time' => '2011-04-25 01:00:00']);
    $nudged = episodeOf($show, 1, 2);
    $nudged->update(['release_date' => '2011-04-25', 'release_time' => '2011-04-25 01:00:00']);

    titleStore()->refresh($show, 'en');

    expect($moved->refresh()->release_date?->toDateString())->toBe('2011-04-17')
        ->and($moved->release_time)->toBeNull()
        ->and($nudged->refresh()->release_date?->toDateString())->toBe('2011-04-24')
        ->and($nudged->release_time?->toIso8601String())->toBe('2011-04-25T01:00:00+00:00');
});
