<?php

use App\Actions\Library\BackfillDrop;
use App\Actions\Library\BackfillStatus;
use App\Actions\Library\MarkWatched;
use App\Catalog\ProgressTotals;
use App\Catalog\TitleStatus;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Enums\PositionStatus;
use App\Library\BackfillBatch;
use App\Library\LibraryStates;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The OPEN attempt — the `media_user_states` row — carries two things at
 * once: the manual status (on hold) and the sessions logged so far. Clearing
 * the status therefore has to RESUME the attempt, keeping the sessions,
 * while throwing the attempt away is a separate, explicit request
 * (`discard_progress`). Collapsing the two would make hours of play vanish
 * behind an innocent "remove status".
 */
beforeEach(function () {
    enableGamesModule();
    enableBooksModule();
});

test('taking a hold off a game resumes the attempt and keeps the logged sessions', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 120])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => 'on_hold'])
        ->assertSuccessful();

    // Pausing paused the playing, not the two hours already played.
    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => null])
        ->assertSuccessful();

    $state = MediaUserState::query()->where('media_item_id', $game->id)->firstOrFail();

    expect($state->progress)->toBe(120)
        ->and($state->status)->toBe(MediaUserStatus::InProgress);
});

test('taking a hold off a book keeps the page position too', function () {
    $user = User::factory()->create();
    $book = MediaItem::factory()->book()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'book', 'ref' => $book->provider_ref]), ['set' => 250])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'book', 'ref' => $book->provider_ref]), ['status' => 'on_hold'])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'book', 'ref' => $book->provider_ref]), ['status' => null])
        ->assertSuccessful();

    $state = MediaUserState::query()->where('media_item_id', $book->id)->firstOrFail();

    expect($state->progress)->toBe(250)
        ->and($state->status)->toBe(MediaUserStatus::InProgress);
});

test('a hold with nothing logged leaves no row behind when it is taken off', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['status' => 'on_hold'])
        ->assertSuccessful();

    expect(MediaUserState::query()->count())->toBe(1);

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['status' => null])
        ->assertSuccessful();

    // Nothing to resume — the row held the status and nothing else.
    expect(MediaUserState::query()->count())->toBe(0);
});

test('discarding the attempt throws the status and the logged sessions away together', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 120])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => null, 'discard_progress' => true])
        ->assertSuccessful();

    expect(MediaUserState::query()->count())->toBe(0);
});

test('discarding works from a hold as well, not only from an open session', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 45])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => 'on_hold'])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => null, 'discard_progress' => true])
        ->assertSuccessful();

    expect(MediaUserState::query()->count())->toBe(0)
        ->and(Play::query()->count())->toBe(0);
});

test('resuming a dropped game reopens it at the frozen hours', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 1800])
        ->assertSuccessful();

    // Dropping freezes the sessions into the entry and closes the state row.
    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => 'dropped'])
        ->assertSuccessful();

    expect(MediaUserState::query()->count())->toBe(0)
        ->and(Play::query()->firstOrFail()->amount)->toBe(1800);

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 1800);

    // "I didn't drop it after all": the drop leaves the history, the hours go
    // back where they were played.
    expect(Play::query()->count())->toBe(0);
});

test('resuming a book dropped at page 120 reopens it at 120', function () {
    $user = User::factory()->create();
    $book = MediaItem::factory()->book()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'book', 'ref' => $book->provider_ref]), ['set' => 120])
        ->assertSuccessful();
    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'book', 'ref' => $book->provider_ref]), ['status' => 'dropped'])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'book', 'ref' => $book->provider_ref]), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 120);
});

test('resuming with discard_progress throws the dropped attempt away whole', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => 'dropped', 'amount' => 600])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => null, 'discard_progress' => true])
        ->assertSuccessful();

    expect(Play::query()->count())->toBe(0)
        ->and(MediaUserState::query()->count())->toBe(0);
});

test('resuming after a second drop lands in the second attempt, in progress', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'amount' => 1800])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))->assertCreated();
    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['add' => 300])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();

    // Its status card offers the second attempt's hours, not the first one's.
    expect(app(LibraryStates::class)->resolveItem($user, $game)->droppedAmount)->toBe(300);

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 300);

    // The first attempt's drop is history; only the second one's left.
    expect(Play::query()->sole()->amount)->toBe(1800);
});

test('starting a dropped game over keeps the drop in history and counts from zero', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'amount' => 1800])
        ->assertSuccessful()
        ->assertJsonPath('data.state.canStartOver', true);

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))
        ->assertCreated()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 0)
        ->assertJsonPath('data.state.playedAmount', 1800)
        // The drop is still in its history, so a closed attempt can still go beside it.
        ->assertJsonPath('data.state.canStartOver', true);

    // Finishing the new attempt closes it beside the drop, which stays.
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'amount' => 600])->assertSuccessful();

    expect(Play::query()->orderBy('id')->get()->map(fn (Play $play): array => [$play->outcome, $play->amount])->all())
        ->toBe([[PlayOutcome::Dropped, 1800], [PlayOutcome::Completed, 600]]);
});

test('starting a dropped show over opens a new cycle under way, the drop kept in the first', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'next_episode' => true])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))
        ->assertCreated()
        ->assertJsonPath('data.state.cycle', 2)
        ->assertJsonPath('data.state.status', null)
        ->assertJsonPath('data.state.inProgress', true)
        ->assertJsonPath('data.state.watchedEpisodes', 0);

    expect(Play::query()->orderBy('id')->pluck('outcome')->all())->toBe([PlayOutcome::Completed, PlayOutcome::Dropped]);

    // Asked again, the cycle nobody has watched yet is the start over asked for.
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))->assertCreated()->assertJsonPath('data.state.cycle', 2);
});

test('a season dropped with its show starts the show over', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $season = MediaItem::query()->where('type', 'season')->sole();

    $this->actingAs($user)->postJson(route('ui.media.plays.store', ['type' => 'show', 'ref' => $show->provider_ref]), ['watched_at' => 'now', 'next_episode' => true]);
    $this->actingAs($user)->putJson(route('ui.media.status.update', ['type' => 'show', 'ref' => $show->provider_ref]), ['status' => 'dropped']);

    expect(app(LibraryStates::class)->resolveItem($user, $season))
        ->status->toBe(PositionStatus::Dropped)
        ->statusInherited->toBeTrue();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', ['type' => 'season', 'ref' => $season->provider_ref]))->assertCreated();

    expect(app(LibraryStates::class)->resolveItem($user, $show)->cycle)->toBe(2);
});

test('a show dropped before an episode was watched has nothing to start over', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.canStartOver', false);

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status' => __('media.only_a_show_watched_to_its_end')]);
});

test('only a title with a history starts over, and only one that holds attempts', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    makeShowTree([1 => ['2020-01-01']]);
    $episode = MediaItem::query()->where('type', 'episode')->sole();

    $this->actingAs($user)->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 60]);

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', ['type' => 'game', 'ref' => $game->provider_ref]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status' => __('media.only_a_title_with_a_history_can')]);

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', ['type' => 'episode', 'ref' => $episode->provider_ref]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => __('media.this_title_type_cannot_be_started_over')]);
});

test('a film started over is watched again beside its drop, at the moment given', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'dropped_at' => '2026-01-01T20:00'])->assertSuccessful();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['watched_at' => '2026-03-01T20:00'])
        ->assertCreated()
        ->assertJsonPath('data.state.watched', true)
        ->assertJsonPath('data.state.status', null);

    expect(Play::query()->orderBy('id')->get()->map(fn (Play $play): array => [$play->outcome, $play->watched_at->format('Y-m-d')])->all())
        ->toBe([[PlayOutcome::Dropped, '2026-01-01'], [PlayOutcome::Completed, '2026-03-01']]);

    // Asked again, it is another viewing: each one stands on its own.
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))->assertCreated()->assertJsonPath('data.state.plays', 2);
});

test('marking a dropped film watched finishes the dropped viewing', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])->assertSuccessful();

    expect(Play::query()->sole()->outcome)->toBe(PlayOutcome::Completed);
});

test('resuming a film clears every drop that ends its history', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $play = Play::factory()->for($user)->for($movie, 'mediaItem');

    $play->create(['watched_at' => '2026-02-01 20:00']);
    $play->dropped()->create(['watched_at' => '2026-03-01 20:00']);
    $play->dropped()->create(['watched_at' => '2026-04-01 20:00']);
    projectLibrary($user);

    $this->actingAs($user)->putJson(route('ui.media.status.update', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', null)
        ->assertJsonPath('data.state.watched', true);

    expect(Play::query()->sole()->outcome)->toBe(PlayOutcome::Completed);
});

test('putting a dropped show on hold resumes it first', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'on_hold');

    expect(Play::query()->count())->toBe(0);
});

test('a session on a dropped game carries on from the hours it was dropped at', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'amount' => 1800])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['add' => 300])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 2100);

    expect(Play::query()->count())->toBe(0);
});

test('resuming a game dropped with no hours still opens it, at zero', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 0);
});

test('a game started over and paused resumes that attempt, the drop under it kept', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'amount' => 1800])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))->assertCreated();
    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['add' => 120])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold'])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 120);

    expect(Play::query()->sole())->outcome->toBe(PlayOutcome::Dropped)->amount->toBe(1800);

    // Throwing the new attempt away leaves the title as it was dropped.
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => null, 'discard_progress' => true])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'dropped')
        ->assertJsonPath('data.state.droppedAmount', 1800);

    expect(Play::query()->sole()->amount)->toBe(1800);
});

test('starting a game over twice opens one attempt', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'amount' => 1800])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))->assertCreated();
    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['add' => 60])->assertSuccessful();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))
        ->assertCreated()
        ->assertJsonPath('data.state.progress', 60);

    expect(MediaUserState::query()->count())->toBe(1)->and(Play::query()->count())->toBe(1);
});

test('dropping an attempt started over before anything was logged records no hours', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'amount' => 1800])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))->assertCreated();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();

    expect(Play::query()->orderBy('id')->pluck('amount')->all())->toBe([1800, null]);
});

test('finishing a dropped book without a count reads it to its end', function () {
    $user = User::factory()->create();
    $book = MediaItem::factory()->book()->create();
    $at = ['type' => 'book', 'ref' => $book->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['set' => 120])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])->assertSuccessful();

    expect(Play::query()->sole())->outcome->toBe(PlayOutcome::Completed)->amount->toBe(app(ProgressTotals::class)->of($book));
});

test('an import of a drop then sessions still opens a new attempt', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $batch = BackfillBatch::begin($user);

    app(BackfillDrop::class)->execute($user, $game, CarbonImmutable::parse('2026-03-01 20:00'), $batch, 1800);
    app(BackfillStatus::class)->execute($user, $game, MediaUserStatus::InProgress, $batch, CarbonImmutable::parse('2026-04-01 20:00'), 300);
    projectLibrary($user);

    expect(app(LibraryStates::class)->resolveItem($user, $game)->status?->value)->toBe('in_progress');

    app(MarkWatched::class)->execute($user, $game, WatchedAt::at(CarbonImmutable::parse('2026-05-01 20:00')));

    expect(Play::query()->orderBy('id')->get()->map(fn (Play $play): array => [$play->outcome, $play->amount])->all())
        ->toBe([[PlayOutcome::Dropped, 1800], [PlayOutcome::Completed, 300]]);
});

test('discard_progress is ignored while dropping — the entry still freezes the hours', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => 'dropped', 'amount' => 600, 'discard_progress' => true])
        ->assertSuccessful();

    $entry = Play::query()->firstOrFail();

    expect($entry->outcome)->toBe(PlayOutcome::Dropped)
        ->and((int) $entry->amount)->toBe(600);
});

test('discard_progress rejects a non-boolean', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['status' => null, 'discard_progress' => 'maybe'])
        ->assertJsonValidationErrors('discard_progress');
});

test('correcting the counter to zero keeps the attempt open instead of erroring', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 90])
        ->assertSuccessful();

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['set' => 0])
        ->assertSuccessful();

    $state = MediaUserState::query()->where('media_item_id', $game->id)->firstOrFail();

    expect($state->progress)->toBe(0);
});

test('unmarking a dropped show takes its episodes and the drop together', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'next_episode' => true])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();

    $this->actingAs($user)->deleteJson(route('ui.media.plays.destroy', $at))
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', null)
        ->assertJsonPath('data.state.watchedEpisodes', 0);

    expect(Play::query()->count())->toBe(0);
});

test('dropping a completed game turns the completion into the drop, with its hours', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-01-01T20:00', 'amount' => 600])->assertSuccessful();
    $playId = $this->getJson(route('ui.media.plays.index', $at))->assertOk()->json('data.0.id');

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'play_id' => $playId, 'dropped_at' => '2026-02-01T20:00'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'dropped')
        ->assertJsonPath('data.state.droppedAmount', 600)
        ->assertJsonPath('data.state.watched', false);

    expect(Play::query()->sole())
        ->outcome->toBe(PlayOutcome::Dropped)
        ->amount->toBe(600)
        ->watched_at->format('Y-m-d')->toBe('2026-02-01');
});

test('dropping a film watched twice turns its latest viewing into the drop', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-01-01T20:00'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-02-01T20:00'])->assertSuccessful();
    $playId = $this->getJson(route('ui.media.plays.index', $at))->assertOk()->json('data.0.id');

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped', 'play_id' => $playId])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'dropped')
        ->assertJsonPath('data.state.plays', 1);

    expect(Play::query()->orderBy('id')->pluck('outcome')->all())->toBe([PlayOutcome::Completed, PlayOutcome::Dropped]);
});

test('putting a completed game on hold takes the completion out and opens the attempt at its hours', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'amount' => 600])->assertSuccessful();
    $playId = $this->getJson(route('ui.media.plays.index', $at))->assertOk()->json('data.0.id');

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold', 'play_id' => $playId])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'on_hold')
        ->assertJsonPath('data.state.progress', 600)
        ->assertJsonPath('data.state.watched', false);

    expect(Play::query()->count())->toBe(0);
});

test('a completed book set in progress again reopens at the page it was finished on', function () {
    $user = User::factory()->create();
    $book = MediaItem::factory()->book()->create();
    $at = ['type' => 'book', 'ref' => $book->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])->assertSuccessful();
    $playId = $this->getJson(route('ui.media.plays.index', $at))->assertOk()->json('data.0.id');

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'in_progress', 'play_id' => $playId])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', app(ProgressTotals::class)->of($book));

    expect(Play::query()->count())->toBe(0);
});

test('putting a film watched twice on hold takes its latest viewing out', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-01-01T20:00'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-02-01T20:00'])->assertSuccessful();
    $playId = $this->getJson(route('ui.media.plays.index', $at))->assertOk()->json('data.0.id');

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold', 'play_id' => $playId])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'on_hold')
        ->assertJsonPath('data.state.plays', 1);

    expect(Play::query()->sole()->watched_at->format('Y-m-d'))->toBe('2026-01-01');
});

test('putting a dropped rewatch of a film on hold takes the drop alone out, the viewing before it stays', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-01-01T20:00'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['status' => 'dropped', 'watched_at' => '2026-02-01T20:00'])->assertCreated();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'on_hold')
        ->assertJsonPath('data.state.plays', 1);

    expect(Play::query()->sole())->outcome->toBe(PlayOutcome::Completed);
});

test('a held replay beside a completion is paused, not reopened from the completion', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'amount' => 600])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['status' => 'in_progress'])->assertCreated();
    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['add' => 60])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.progress', 60);

    expect(Play::query()->sole()->amount)->toBe(600);
});

test('a show watched to its end can be dropped: what comes next is not watched', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    $show->update(['status' => TitleStatus::Ended]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'dropped')
        ->assertJsonPath('data.state.watchedEpisodes', 1);
});

test('a watched episode has nothing left to skip', function () {
    $user = User::factory()->create();
    makeShowTree([1 => ['2020-01-01']]);
    $at = ['type' => 'episode', 'ref' => MediaItem::query()->where('type', 'episode')->sole()->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])->assertSuccessful();

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertUnprocessable();
});

test('a new attempt goes beside the history in the status asked for', function (string $status, array $entries, ?string $open) {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-01-01T20:00', 'amount' => 600])->assertSuccessful();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['status' => $status, 'watched_at' => '2026-03-01T20:00', 'amount' => 120])
        ->assertCreated();

    expect(Play::query()->orderBy('id')->get()->map(fn (Play $play): array => [$play->outcome->value, $play->amount])->all())->toBe($entries)
        ->and(MediaUserState::query()->first()?->status?->value)->toBe($open);
})->with([
    'in progress' => ['in_progress', [['completed', 600]], 'in_progress'],
    'on hold' => ['on_hold', [['completed', 600]], 'on_hold'],
    'completed' => ['completed', [['completed', 600], ['completed', 120]], null],
    'dropped' => ['dropped', [['completed', 600], ['dropped', 120]], null],
]);

test('a closed attempt added beside an open one leaves the open one alone', function () {
    $user = User::factory()->create();
    $book = MediaItem::factory()->book()->create();
    $at = ['type' => 'book', 'ref' => $book->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => '2026-01-01T20:00'])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.progress.update', $at), ['set' => 40])->assertSuccessful();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['status' => 'completed', 'watched_at' => '2019-05-01'])
        ->assertCreated()
        ->assertJsonPath('data.state.status', 'in_progress')
        ->assertJsonPath('data.state.progress', 40)
        ->assertJsonPath('data.state.plays', 2);

    // The whole length, as finishing it counts.
    $pages = app(ProgressTotals::class)->of($book);

    expect(Play::query()->orderBy('id')->pluck('amount')->all())->toBe([$pages, $pages]);
});

test('one attempt is open at a time', function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'amount' => 600])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['status' => 'in_progress'])->assertCreated();

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at), ['status' => 'on_hold'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status' => __('media.an_attempt_is_already_open')]);
});

test('a new attempt refuses a status its title cannot take', function (string $type, string $status, string $message) {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    $movie = MediaItem::factory()->movie()->create();
    $ref = $type === 'show' ? $show->provider_ref : $movie->provider_ref;

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', ['type' => $type, 'ref' => $ref]), ['status' => $status])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status' => __($message)]);
})->with([
    'a show takes none' => ['show', 'on_hold', 'media.a_new_cycle_takes_no_status'],
    'a film is not in progress' => ['movie', 'in_progress', 'media.this_title_type_has_no_progress_of_its_own'],
]);

test('a show half way through carries on rather than starting over', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now', 'next_episode' => true])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'on_hold'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.canStartOver', false);

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status' => __('media.only_a_show_watched_to_its_end')]);
});

test('a finished show starts over into a new cycle', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    $at = ['type' => 'show', 'ref' => $show->provider_ref];

    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.canStartOver', true);

    $this->actingAs($user)->postJson(route('ui.media.attempts.store', $at))
        ->assertCreated()
        ->assertJsonPath('data.state.cycle', 2)
        ->assertJsonPath('data.state.canStartOver', false);
});

test('a skipped episode is unskipped, or watched in place of the skip', function () {
    $user = User::factory()->create();
    makeShowTree([1 => ['2020-01-01']]);
    $at = ['type' => 'episode', 'ref' => MediaItem::query()->where('type', 'episode')->sole()->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', 'dropped');

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', null);

    expect(Play::query()->count())->toBe(0);

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.watched', true)
        ->assertJsonPath('data.state.status', null);

    expect(Play::query()->sole()->outcome)->toBe(PlayOutcome::Completed);
});

test('a skipped season is unskipped, or watched whole in one write', function () {
    $user = User::factory()->create();
    makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $at = ['type' => 'season', 'ref' => MediaItem::query()->where('type', 'season')->sole()->provider_ref];

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();
    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => null])
        ->assertSuccessful()
        ->assertJsonPath('data.state.status', null)
        ->assertJsonPath('data.state.remainingEpisodes', 2);

    $this->actingAs($user)->putJson(route('ui.media.status.update', $at), ['status' => 'dropped'])->assertSuccessful();
    $this->actingAs($user)->postJson(route('ui.media.plays.store', $at), ['watched_at' => 'now'])
        ->assertSuccessful()
        ->assertJsonPath('data.state.watched', true)
        ->assertJsonPath('data.state.status', null);

    expect(Play::query()->where('outcome', PlayOutcome::Dropped->value)->count())->toBe(0);
});
