<?php

use App\Actions\Library\DeletePlay;
use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\StartRewatch;
use App\Enums\PlayOutcome;
use App\Library\Events\PlayRecorded;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Logging a show from half way: its first entry, on a later episode, takes the
 * ones before it along, and the window says beforehand which those are.
 */
function markWithEarlier(User $user, MediaItem $episode, string $at = 'now'): TestResponse
{
    return test()->actingAs($user)->postJson(route('ui.media.plays.store', ['type' => $episode->type, 'ref' => $episode->provider_ref]), ['watched_at' => $at, 'mark_earlier' => true]);
}

function earlierOf(User $user, string $type, string $ref): TestResponse
{
    return test()->actingAs($user)->getJson(route('ui.media.plays.earlier', ['type' => $type, 'ref' => $ref]))->assertOk();
}

/** @return list<string> the codes of the episodes with an entry, in hierarchy order, one per entry */
function watchedCodes(User $user): array
{
    return Play::query()->where('user_id', $user->id)->with('mediaItem.parent')->get()
        ->map(fn (Play $play): string => "{$play->mediaItem->parent?->number}x{$play->mediaItem->number}")->sort()->values()->all();
}

test('an episode marked with the earlier ones takes every aired one before it, under the one date', function () {
    $user = User::factory()->create();
    $show = makeShowTree([0 => ['2019-12-24'], 1 => ['2020-01-01', '2020-01-08'], 2 => ['2020-02-01', '2020-02-08', '2020-02-15']]);

    markWithEarlier($user, episodeOf($show, 2, 2), '2026-10-01T20:00')->assertCreated()->assertJsonPath('meta.created', 4);

    expect(watchedCodes($user))->toBe(['1x1', '1x2', '2x1', '2x2'])
        ->and(Play::query()->distinct()->pluck('watched_at')->map->toDateTimeString()->all())->toBe(['2026-10-01 20:00:00']);
});

test('the release date gives each episode its own day', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15']]);

    markWithEarlier($user, episodeOf($show, 1, 3), 'release');

    expect(Play::query()->orderBy('watched_at')->get()->map(fn (Play $play): ?string => $play->watched_at?->toDateString())->all())
        ->toBe(['2020-01-01', '2020-01-08', '2020-01-15']);
});

test('a date nobody remembers leaves them all without one', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    markWithEarlier($user, episodeOf($show, 1, 2), 'unknown');

    expect(Play::query()->whereNull('watched_at')->count())->toBe(2);
});

test('an episode that has not aired is not taken along', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', null, '2030-01-01', '2020-01-22']]);

    markWithEarlier($user, episodeOf($show, 1, 4))->assertJsonPath('meta.created', 2);

    expect(watchedCodes($user))->toBe(['1x1', '1x4']);
});

test('a show with any history keeps its gaps', function (Closure $history) {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15'], 2 => ['2020-02-01']]);
    $history($user, $show);
    $watched = Play::query()->where('outcome', PlayOutcome::Completed)->count();

    earlierOf($user, 'episode', episodeOf($show, 2, 1)->provider_ref)->assertJsonPath('data', null);
    markWithEarlier($user, episodeOf($show, 2, 1))->assertJsonPath('meta.created', 1);

    expect(Play::query()->where('outcome', PlayOutcome::Completed)->count())->toBe($watched + 1);
})->with([
    'an episode watched' => [fn (User $user, MediaItem $show) => app(MarkWatched::class)->execute($user, episodeOf($show, 1, 2), WatchedAt::now())],
    'an episode skipped' => [fn (User $user, MediaItem $show) => app(DropAttempt::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now())],
    'a season skipped' => [fn (User $user, MediaItem $show) => app(DropAttempt::class)->execute($user, seasonOf($show, 1), WatchedAt::now())],
    'the whole show dropped' => [fn (User $user, MediaItem $show) => app(DropAttempt::class)->execute($user, $show, WatchedAt::now())],
    'a rewatch left without an entry' => [function (User $user, MediaItem $show) {
        app(MarkWatched::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
        app(StartRewatch::class)->execute($user, $show);
        Play::query()->get()->each(fn (Play $play) => app(DeletePlay::class)->execute($user, $play));
    }],
    'a rewatch begun' => [function (User $user, MediaItem $show) {
        app(MarkWatched::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
        app(StartRewatch::class)->execute($user, $show);
    }],
]);

test("another user's history does not take the offer away", function () {
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute(User::factory()->create(), $show, WatchedAt::now());

    earlierOf(User::factory()->create(), 'episode', episodeOf($show, 1, 2)->provider_ref)->assertJsonPath('data.count', 1);
});

test('without the word an episode is marked alone', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    test()->actingAs($user)->postJson(route('ui.media.plays.store', ['type' => 'episode', 'ref' => episodeOf($show, 1, 2)->provider_ref]), ['watched_at' => 'now'])
        ->assertJsonPath('meta.created', 1);
});

test('the whole run is announced once', function () {
    Event::fake([PlayRecorded::class]);
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15']]);

    markWithEarlier($user, episodeOf($show, 1, 3));

    Event::assertDispatchedOnce(PlayRecorded::class);
    Event::assertDispatched(PlayRecorded::class, fn (PlayRecorded $event): bool => $event->itemType === 'episode' && count($event->plays) === 3);
});

test('only an episode has earlier ones to mark', function (Closure $item) {
    $user = User::factory()->create();
    $media = $item();

    markWithEarlier($user, $media)->assertJsonValidationErrors('mark_earlier');
    earlierOf($user, $media->type, $media->provider_ref)->assertJsonPath('data', null);
})->with([
    'a film' => [fn () => MediaItem::factory()->movie()->create()],
    'a season' => [fn () => seasonOf(makeShowTree([1 => ['2020-01-01'], 2 => ['2020-02-01']]), 2)],
    'a show' => [fn () => makeShowTree([1 => ['2020-01-01']])],
    'an issue of a comic' => [function () {
        enableComicsModule();
        $comic = MediaItem::factory()->comic()->create();

        return MediaItem::factory()->create(['type' => 'issue', 'provider' => 'comicvine', 'parent_id' => $comic->id, 'number' => 2, 'refreshed_at' => now()]);
    }],
]);

test('the offer names how many episodes wait before this one, and from which to which', function () {
    $user = User::factory()->create();
    $show = makeShowTree([0 => ['2019-12-24'], 1 => ['2020-01-01', '2020-01-08'], 2 => ['2020-02-01', '2020-02-08']]);

    earlierOf($user, 'episode', episodeOf($show, 2, 2)->provider_ref)
        ->assertJsonPath('data.count', 3)
        ->assertJsonPath('data.first.seasonNumber', 1)->assertJsonPath('data.first.number', 1)
        ->assertJsonPath('data.last.seasonNumber', 2)->assertJsonPath('data.last.number', 1);

    earlierOf($user, 'episode', episodeOf($show, 1, 1)->provider_ref)->assertJsonPath('data', null);
    earlierOf($user, 'episode', episodeOf($show, 0, 1)->provider_ref)->assertJsonPath('data', null);
});

test('a show nobody touched is counted at its provider, stores nothing, and the write marks as many', function () {
    Http::fake(['*/tv/1399*' => tmdbShowAnswer(), ...providerDictionaryFakes()]);
    $user = User::factory()->create();
    $ref = '1399:2:2';

    $offer = earlierOf($user, 'episode', $ref)->json('data');

    expect(MediaItem::query()->count())->toBe(0)
        ->and($offer['first'])->toMatchArray(['ref' => '1399:1:1', 'seasonNumber' => 1, 'number' => 1])
        ->and($offer['last'])->toMatchArray(['ref' => '1399:2:1', 'seasonNumber' => 2, 'number' => 1]);

    test()->actingAs($user)->postJson(route('ui.media.plays.store', ['type' => 'episode', 'ref' => $ref]), ['watched_at' => 'now', 'mark_earlier' => true])
        ->assertJsonPath('meta.created', $offer['count'] + 1);
});

test('an episode listed before this one that has not aired is not counted', function () {
    $second = jsonFixture('tmdb/season2');
    $second['episodes'][0]['air_date'] = today()->addMonth()->toDateString();
    Http::fake(['*/tv/1399*' => tmdbShowAnswer(seasons: [...tmdbShowSeasons(), 2 => $second]), ...providerDictionaryFakes()]);

    earlierOf(User::factory()->create(), 'episode', '1399:2:2')->assertJsonPath('data.last.seasonNumber', 1);
});

test('a special marked with the earlier ones is marked alone', function () {
    $user = User::factory()->create();
    $show = makeShowTree([0 => ['2019-12-24', '2020-12-24'], 1 => ['2020-01-01']]);

    markWithEarlier($user, episodeOf($show, 0, 2))->assertJsonPath('meta.created', 1);
});

test('a special of a show nobody touched has nothing before it', function () {
    Http::fake(['*/tv/1399*' => tmdbShowAnswer(), ...providerDictionaryFakes()]);

    earlierOf(User::factory()->create(), 'episode', '1399:0:1')->assertJsonPath('data', null);
});

test('an episode its stored show does not hold yet offers nothing', function () {
    $show = showWithRefs('1399', [1 => ['2020-01-01']]);

    earlierOf(User::factory()->create(), 'episode', "{$show->provider_ref}:1:2")->assertJsonPath('data', null);
});
