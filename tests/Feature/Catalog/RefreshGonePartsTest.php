<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Library\MovePartHistory;
use App\Actions\Media\RefreshTitle;
use App\Actions\Media\RetireGoneTitle;
use App\Catalog\TitleStore;
use App\Events\Media\PartsVanished;
use App\Library\WatchedAt;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\Person;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function refreshShow(): MediaItem
{
    $show = MediaItem::query()->where(['type' => 'show', 'provider_ref' => '1399'])->firstOrFail();
    // The provider's answers are cached; the refresh must see the new one.
    Cache::flush();
    app(RefreshTitle::class)->execute($show, 'en');

    return $show;
}

test('an episode the provider dropped goes when nobody holds anything on it', function () {
    $season1 = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season1);
    app(TitleStore::class)->persist('show', '1399', 'en');

    $season1['episodes'] = array_slice($season1['episodes'], 0, 1);
    refreshShow();

    expect(MediaItem::query()->where('provider_ref', '1399:1:2')->exists())->toBeFalse()
        ->and(MediaItem::query()->where('provider_ref', '1399:1:1')->exists())->toBeTrue();
});

test('an episode the provider dropped stays when somebody watched it', function () {
    $season1 = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season1);
    $episode = app(TitleStore::class)->persist('episode', '1399:1:2', 'en');
    app(MarkWatched::class)->execute(User::factory()->create(), $episode, WatchedAt::at(CarbonImmutable::now()));

    $season1['episodes'] = array_slice($season1['episodes'], 0, 1);
    refreshShow();

    expect($episode->fresh())->not->toBeNull();
});

test('the first refresh after the last viewer moves their history removes the archived episode', function () {
    $season = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season);
    $old = app(TitleStore::class)->persist('episode', '1399:1:2', 'en');
    $target = MediaItem::query()->where('provider_ref', '1399:1:1')->sole();
    $users = User::factory()->count(2)->create();
    foreach ($users as $user) {
        app(MarkWatched::class)->execute($user, $old, WatchedAt::releaseDate());
    }

    $season['episodes'] = array_slice($season['episodes'], 0, 1);
    refreshShow();
    $old->refresh();
    $new = [];
    Event::listen(PartsVanished::class, function (PartsVanished $event) use (&$new): void {
        $new = [...$new, ...$event->partIds];
    });

    foreach ($users as $index => $user) {
        app(MovePartHistory::class)->execute($user, $old, $target->id, $target->provider_ref);
        refreshShow();
        expect($old->fresh() === null)->toBe($index === 1);
    }
    expect($new)->toBeEmpty();
});

test('a season answered with no episodes keeps the ones stored', function () {
    $season1 = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season1);
    app(TitleStore::class)->persist('show', '1399', 'en');

    $season1['episodes'] = [];
    refreshShow();

    expect(MediaItem::query()->where('provider_ref', 'like', '1399:1:%')->count())->toBe(2);
});

test('a withdrawn episode keeps a personal bell but not one inherited from a creator', function () {
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $personal = episodeOf($show, 1, 1);
    $inherited = episodeOf($show, 1, 2);
    Follow::factory()->create(['media_item_id' => $personal->id]);
    $follow = Follow::factory()->create(['media_item_id' => $inherited->id]);
    $follow->viaPeople()->attach(Person::factory()->create());

    Event::dispatch(new PartsVanished([$personal->id, $inherited->id]));

    expect($personal->fresh())->not->toBeNull()
        ->and($inherited->fresh())->toBeNull();
});

test('checking withdrawn episodes for holdings does not query each episode', function () {
    $show = makeShowTree([1 => ['2020-01-01'], 2 => array_fill(0, 20, '2021-01-01')]);
    $one = [episodeOf($show, 1, 1)->id];
    $many = seasonOf($show, 2)->children()->pluck('id')->all();

    expectSameQueries(
        queriesRunBy(fn () => Event::dispatch(new PartsVanished($one))),
        queriesRunBy(fn () => Event::dispatch(new PartsVanished($many))),
    );
});

/**
 * The transaction level each query ran at, the deletion of a title included:
 * the check that nobody holds the title must share the deletion's, so a hold
 * written in between is either seen or waits.
 *
 * @return list<array{string, int}>
 */
function queriesWithTheirTransaction(Closure $work): array
{
    $ran = [];
    DB::listen(function (QueryExecuted $query) use (&$ran): void {
        $ran[] = [$query->sql, $query->connection->transactionLevel()];
    });

    $work();

    return $ran;
}

test('whether anyone holds a gone title or part is asked in the transaction that deletes it', function (string $gone) {
    $outside = DB::transactionLevel();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $movie = MediaItem::factory()->movie()->create();

    $ran = queriesWithTheirTransaction(fn () => $gone === 'title'
        ? app(RetireGoneTitle::class)->execute($movie)
        : Event::dispatch(new PartsVanished([episodeOf($show, 1, 2)->id])));
    $deletion = array_key_last(array_filter($ran, fn (array $query): bool => str_starts_with($query[0], 'delete from "media_items"')));
    $check = array_key_last(array_filter(array_slice($ran, 0, $deletion, true), fn (array $query): bool => str_contains($query[0], 'from "list_items"')));

    expect($deletion)->not->toBeNull()
        ->and($check)->not->toBeNull()
        ->and($ran[$deletion][1])->toBeGreaterThan($outside)
        ->and($ran[$check][1])->toBe($ran[$deletion][1]);
})->with(['title', 'part']);
