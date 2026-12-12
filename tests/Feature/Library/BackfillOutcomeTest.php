<?php

use App\Actions\Library\BackfillCreatorFollow;
use App\Actions\Library\BackfillCycle;
use App\Actions\Library\BackfillDrop;
use App\Actions\Library\BackfillFollow;
use App\Actions\Library\BackfillPlay;
use App\Actions\Library\BackfillRating;
use App\Actions\Library\BackfillStatus;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorRef;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\PlayDating;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Person;
use App\Models\Play;
use App\Models\Rating;
use App\Models\User;
use App\Models\WatchCycle;
use Carbon\CarbonImmutable;

/**
 * A backfill never overwrites, and says why it left something out: held
 * already as given, held with the user's own value, or kept out by a rule.
 */
test('a rating is written once, then held as given or held as the user\'s own', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $rate = app(BackfillRating::class);

    expect($rate->execute($user, $movie, 8))->toBe(BackfillOutcome::Written)
        ->and($rate->execute($user, $movie, 8))->toBe(BackfillOutcome::Present)
        ->and($rate->execute($user, $movie, 6))->toBe(BackfillOutcome::Differs)
        ->and(Rating::query()->where('user_id', $user->id)->sole()->rating)->toBe(8);
});

test('a status is written once, then held as given or held as the user\'s own', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $status = app(BackfillStatus::class);
    $batch = BackfillBatch::begin($user);

    expect($status->execute($user, $movie, MediaUserStatus::OnHold, $batch))->toBe(BackfillOutcome::Written)
        ->and($status->execute($user, $movie, MediaUserStatus::OnHold, $batch))->toBe(BackfillOutcome::Present)
        ->and($status->execute($user, $movie, MediaUserStatus::InProgress, $batch))->toBe(BackfillOutcome::Differs)
        ->and(MediaUserState::query()->where('user_id', $user->id)->sole()->status)->toBe(MediaUserStatus::OnHold);
});

test('a status a part of a title cannot hold is refused', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);

    expect(app(BackfillStatus::class)->execute($user, episodeOf($show, 1, 1), MediaUserStatus::OnHold, BackfillBatch::begin($user)))
        ->toBe(BackfillOutcome::Refused);
});

test('a drop the history has moved past is refused, a repeated one held already', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $drop = app(BackfillDrop::class);
    $batch = BackfillBatch::begin($user);

    app(BackfillPlay::class)->execute($user, $movie, CarbonImmutable::parse('2026-03-01 20:00'));

    expect($drop->execute($user, $movie, CarbonImmutable::parse('2026-02-01 20:00'), $batch))->toBe(BackfillOutcome::Refused)
        ->and($drop->execute($user, $movie, CarbonImmutable::parse('2026-04-01 20:00'), $batch))->toBe(BackfillOutcome::Written)
        ->and($drop->execute($user, $movie, CarbonImmutable::parse('2026-04-01 20:00'), $batch))->toBe(BackfillOutcome::Present);
});

test('a viewing given twice is held already the second time', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $play = app(BackfillPlay::class);

    expect($play->execute($user, $movie, CarbonImmutable::parse('2026-03-01 20:00')))->toBe(BackfillOutcome::Written)
        ->and($play->execute($user, $movie, CarbonImmutable::parse('2026-03-01 20:00')))->toBe(BackfillOutcome::Present);
});

test('an undated entry is not imported twice once the title gains a release date, or its date moves', function (?string $before, string $after) {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create(['release_date' => $before]);
    $play = app(BackfillPlay::class);

    $first = $play->execute($user, $movie, null);
    $movie->update(['release_date' => $after]);

    expect($first)->toBe(BackfillOutcome::Written)
        ->and($play->execute($user, $movie, null))->toBe(BackfillOutcome::Present)
        ->and($user->plays()->count())->toBe(1);
})->with([
    'gains one' => [null, '2020-05-01'],
    'moves' => ['2020-05-01', '2020-06-12'],
]);

test('an undated entry written during a rewatch is the same entry once the episode gains its air date', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => [null]]);
    $episode = episodeOf($show, 1, 1);
    $play = app(BackfillPlay::class);
    app(BackfillCycle::class)->execute($user, $show, 2, CarbonImmutable::parse('2026-01-01 20:00'));

    $play->execute($user, $episode, null);
    $episode->update(['release_date' => '2020-01-01']);
    refreshTitle($show);

    expect($play->execute($user, $episode, null))->toBe(BackfillOutcome::Present)
        ->and($user->plays()->count())->toBe(1);
});

test('a numbered cycle and its first viewing are written together', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    Play::creating(fn () => throw new RuntimeException('The disk is full.'));

    expect(fn () => app(BackfillPlay::class)->execute($user, episodeOf($show, 1, 1), CarbonImmutable::parse('2026-01-10 20:00'), cycle: 2))
        ->toThrow(RuntimeException::class);

    // A retried import finds nothing half-written: no cycle without the viewing that made it.
    expect(WatchCycle::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a date of last activity never moves a viewing into a later rewatch', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    $episode = episodeOf($show, 1, 1);
    $play = app(BackfillPlay::class);

    $play->execute($user, $episode, CarbonImmutable::parse('2026-01-10 20:00'), dating: PlayDating::Activity);
    app(BackfillCycle::class)->execute($user, $show, 2, CarbonImmutable::parse('2026-02-01 20:00'));

    expect($play->execute($user, $episode, CarbonImmutable::parse('2026-03-01 20:00'), dating: PlayDating::Activity))->toBe(BackfillOutcome::Present)
        ->and($user->plays()->sole()->watch_cycle_id)->toBeNull();
});

test('a bell is written once, then held as given or held as the user\'s own', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $follow = app(BackfillFollow::class);

    expect($follow->execute($user, $movie, FollowMode::Mute))->toBe(BackfillOutcome::Written)
        ->and($follow->execute($user, $movie, FollowMode::Mute))->toBe(BackfillOutcome::Present)
        ->and($follow->execute($user, $movie, FollowMode::Follow))->toBe(BackfillOutcome::Differs);
});

test('a bell on a creator is written once, then held as given or held as the user\'s own', function () {
    $user = User::factory()->create();
    $person = new CreatorRef(CreatorKind::Person, 'tmdb', Person::factory()->create()->provider_ref);
    $follow = app(BackfillCreatorFollow::class);

    // Muted: a bell that rings asks the provider for the creator's work.
    expect($follow->execute($user, $person, 'Alex Doe', FollowMode::Mute, 'en'))->toBe(BackfillOutcome::Written)
        ->and($follow->execute($user, $person, 'Alex Doe', FollowMode::Mute, 'en'))->toBe(BackfillOutcome::Present)
        ->and($follow->execute($user, $person, 'Alex Doe', FollowMode::Follow, 'en'))->toBe(BackfillOutcome::Differs);
});
