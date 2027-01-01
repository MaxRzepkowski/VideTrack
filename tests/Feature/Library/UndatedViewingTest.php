<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\StartOver;
use App\Actions\Library\UndoDrop;
use App\Actions\Media\BuildWatchStats;
use App\Actions\Users\UpdatePreferences;
use App\Enums\PlayOutcome;
use App\Library\AttemptStatus;
use App\Library\LibraryStates;
use App\Library\PlayDatePrecision;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Carbon\CarbonImmutable;

/*
 * A viewing nobody remembers the date of: it counts like any other, and is
 * older than every dated one.
 */

/** @return list<array{string, string|null}> the user's entries as outcome and day, newest first */
function datedHistory(User $user): array
{
    return array_values(Play::query()->where('user_id', $user->id)->newestFirst()->get()
        ->map(fn (Play $play): array => [$play->outcome->value, $play->watched_at?->toDateString()])->all());
}

test('a film watched on a day nobody remembers is watched, without a date', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create(['runtime' => 100]);

    app(MarkWatched::class)->execute($user, $movie, WatchedAt::unknown());

    $state = app(LibraryStates::class)->resolveItem($user, $movie);

    expect($state->watched)->toBeTrue()
        ->and($state->plays)->toBe(1)
        ->and($state->watchedAt)->toBeNull()
        ->and(app(BuildWatchStats::class)->execute($user)['movie']->amount)->toBe(100);
});

test('a dated viewing is the last one whichever was added later', function (bool $undatedFirst) {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $dates = [WatchedAt::unknown(), WatchedAt::at(CarbonImmutable::parse('2016-05-01 20:00'))];

    foreach ($undatedFirst ? $dates : array_reverse($dates) as $at) {
        app(MarkWatched::class)->execute($user, $movie, $at);
    }

    expect(datedHistory($user))->toBe([['completed', '2016-05-01'], ['completed', null]])
        ->and(app(LibraryStates::class)->resolveItem($user, $movie)->watchedAt)->toStartWith('2016-05-01');
})->with(['without a date first' => true, 'with a date first' => false]);

test('a show watched on days nobody remembers is watched to its end', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08'], 2 => ['2021-01-01']]);

    app(MarkWatched::class)->execute($user, seasonOf($show, 1), WatchedAt::unknown());
    expect(app(LibraryStates::class)->resolveItem($user, $show)->nextEpisode?->seasonNumber)->toBe(2);

    app(MarkWatched::class)->execute($user, $show, WatchedAt::unknown());
    $state = app(LibraryStates::class)->resolveItem($user, $show);

    expect($user->plays()->whereNull('watched_at')->count())->toBe(3)
        ->and($state->watched)->toBeTrue()
        ->and($state->completedCycles)->toBe(1)
        ->and($state->watchedAt)->toBeNull();
});

test('a film dropped on a day nobody remembers stands dropped, and finished later takes its place', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();

    app(DropAttempt::class)->execute($user, $movie, WatchedAt::unknown());
    $state = app(LibraryStates::class)->resolveItem($user, $movie);

    expect($state->status?->value)->toBe('dropped')
        ->and($state->droppedAt)->toBeNull()
        ->and($state->watched)->toBeFalse();

    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-02-01 20:00')));

    expect(datedHistory($user))->toBe([['completed', '2026-02-01']])
        ->and(UndoneDrop::query()->sole()->dropped_at)->toBeNull();
});

test('a drop without a date is taken back as any other, and a game dropped so can be started over', function () {
    enableGamesModule();
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $game = MediaItem::factory()->game()->create();

    app(DropAttempt::class)->execute($user, $movie, WatchedAt::unknown());
    app(UndoDrop::class)->execute($user, $movie);
    app(DropAttempt::class)->execute($user, $game, WatchedAt::unknown(), 90);

    expect(app(LibraryStates::class)->resolveItem($user, $movie)->status)->toBeNull()
        ->and(app(LibraryStates::class)->resolveItem($user, $game)->canStartOver)->toBeTrue();

    app(StartOver::class)->execute($user, $game, AttemptStatus::Completed, WatchedAt::unknown(), 60);

    expect(datedHistory($user))->toBe([['completed', null], ['dropped', null]])
        ->and(app(LibraryStates::class)->resolveItem($user, $game)->watched)->toBeTrue();
});

test('a completion turned into a drop keeps the day it was logged under, takes another moment, or loses its date', function (WatchedAt $at, ?string $stored, PlayDatePrecision $precision) {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $movie = MediaItem::factory()->movie()->create();
    $play = Play::factory()->onDay('2026-02-01')->create(['user_id' => $user->id, 'media_item_id' => $movie->id]);
    projectLibrary($user);

    app(DropAttempt::class)->execute($user, $movie, $at, playId: $play->id);

    expect($play->refresh()->outcome)->toBe(PlayOutcome::Dropped)
        ->and($play->watched_at?->toDateTimeString())->toBe($stored)
        ->and($play->date_precision)->toBe($precision);
})->with([
    'the start of its day, as it is shown' => [fn () => WatchedAt::at(CarbonImmutable::parse('2026-02-01T00:00:00+01:00')), '2026-02-01 12:00:00', PlayDatePrecision::Day],
    'an hour of that day' => [fn () => WatchedAt::at(CarbonImmutable::parse('2026-02-01T20:00:00Z')), '2026-02-01 20:00:00', PlayDatePrecision::Exact],
    'no date' => [fn () => WatchedAt::unknown(), null, PlayDatePrecision::Exact],
]);

test('a drop logged by its day keeps that day when it is finished at the moment shown', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $movie = MediaItem::factory()->movie()->create();
    $play = Play::factory()->onDay('2026-02-01')->dropped()->create(['user_id' => $user->id, 'media_item_id' => $movie->id]);
    projectLibrary($user);

    $shown = CarbonImmutable::parse((string) app(LibraryStates::class)->resolveItem($user, $movie)->droppedAt);

    expect($shown->equalTo('2026-02-01T00:00:00+01:00'))->toBeTrue();

    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at($shown));

    expect($play->refresh()->outcome)->toBe(PlayOutcome::Completed)
        ->and($play->watched_at?->toDateTimeString())->toBe('2026-02-01 12:00:00')
        ->and($play->date_precision)->toBe(PlayDatePrecision::Day);
});

test('the card and the history name the same last entry when a day without an hour meets an hour of that day', function (PlayOutcome $outcome, string $fact) {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $movie = MediaItem::factory()->movie()->create();
    Play::factory()->onDay('2026-02-01')->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'outcome' => $outcome]);
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-02-01 09:30:00', 'outcome' => $outcome]);
    projectLibrary($user);

    $last = $this->actingAs($user)->getJson(route('ui.media.plays.index', ['type' => 'movie', 'ref' => $movie->provider_ref]))->assertOk()->json('data.0.watchedAt');

    expect(app(LibraryStates::class)->resolveItem($user, $movie)->{$fact})->toBe($last);
})->with([
    'finished' => [PlayOutcome::Completed, 'watchedAt'],
    'dropped' => [PlayOutcome::Dropped, 'droppedAt'],
]);

test('a title last finished on a bare day stands in the library at its start on the viewer\'s calendar, also after they change their timezone', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $movie = MediaItem::factory()->movie()->create();
    Play::factory()->onDay('2026-02-01')->create(['user_id' => $user->id, 'media_item_id' => $movie->id]);
    projectLibrary($user);

    $shown = fn (): CarbonImmutable => CarbonImmutable::parse((string) app(LibraryStates::class)->resolveItem($user, $movie)->watchedAt);

    expect($shown()->equalTo('2026-02-01T00:00:00+01:00'))->toBeTrue();

    app(UpdatePreferences::class)->execute($user, ['timezone' => 'America/New_York']);

    expect($shown()->equalTo('2026-02-01T00:00:00-05:00'))->toBeTrue();
});
