<?php

use App\Enums\PlayOutcome;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

/**
 * A time a client writes without a zone is the user's own wall clock, what
 * they saw when they watched; one that names its zone is that instant. The
 * test clock stands at 2026-10-10 12:00 UTC, 14:00 in Warsaw.
 */
function playStampedBy(string $watchedAt, ?string $timezone = 'Europe/Warsaw'): Play
{
    $user = User::factory()->create(['preferences' => $timezone === null ? [] : ['timezone' => $timezone]]);
    Sanctum::actingAs($user, ['read', 'write']);
    $movie = MediaItem::factory()->movie()->create();

    test()->postJson(route('api.v1.media.plays.store', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['watched_at' => $watchedAt])
        ->assertCreated();

    return Play::query()->where('user_id', $user->id)->sole();
}

test('a written time lands on the instant it names', function (string $written, string $instant) {
    expect(playStampedBy($written)->watched_at?->getTimestamp())->toBe(CarbonImmutable::parse($instant)->getTimestamp());
})->with([
    'a time on the user\'s clock' => ['2026-03-01T21:30', '2026-03-01T20:30:00Z'],
    'a day on the user\'s calendar, at its start' => ['2026-03-01', '2026-02-28T23:00:00Z'],
    'a summer time on the user\'s clock' => ['2026-07-01T21:30', '2026-07-01T19:30:00Z'],
    'what the watched window sends' => ['2026-03-01T21:30:00.000Z', '2026-03-01T21:30:00Z'],
    'first autumn occurrence' => ['2025-10-26T02:30+02:00', '2025-10-26T00:30:00Z'],
    'second autumn occurrence' => ['2025-10-26T02:30+01:00', '2025-10-26T01:30:00Z'],
    'spring time with an explicit offset' => ['2026-03-29T02:30+01:00', '2026-03-29T01:30:00Z'],
    'a time in UTC' => ['2026-03-01T21:30:00Z', '2026-03-01T21:30:00Z'],
    'a time with an offset' => ['2026-03-01T21:30+05:00', '2026-03-01T16:30:00Z'],
    'a time to the second, kept to the minute' => ['2026-03-01T21:30:45+05:00', '2026-03-01T16:30:00Z'],
    'a time to the second on the user\'s clock' => ['2026-03-01T21:30:45', '2026-03-01T20:30:00Z'],
    'a time to the microsecond' => ['2026-03-01T21:30:45.123456Z', '2026-03-01T21:30:00Z'],
]);

test('a user without a timezone of their own writes on the instance\'s clock', function () {
    expect(playStampedBy('2026-03-01T21:30', timezone: null)->watched_at?->toDateTimeString())->toBe('2026-03-01 21:30:00');
});

test('what just happened on the user\'s clock is not in the future', function (string $timezone, string $written) {
    expect(playStampedBy($written, $timezone)->watched_at?->isPast())->toBeTrue();
})->with([
    'minutes ago in Warsaw, ahead of UTC' => ['Europe/Warsaw', '2026-10-10T13:55'],
    'today where the date has already turned' => ['Pacific/Kiritimati', '2026-10-11'],
]);

test('what is still to come on the user\'s clock is refused', function (string $written) {
    Sanctum::actingAs(User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]), ['read', 'write']);
    $movie = MediaItem::factory()->movie()->create();

    $this->postJson(route('api.v1.media.plays.store', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['watched_at' => $written])
        ->assertJsonValidationErrors(['watched_at' => __('app.pick_a_valid_date_no_later')]);

    expect(Play::query()->count())->toBe(0);
})->with([
    'a skipped local minute' => ['2026-03-29T02:30'],
    'a skipped local second' => ['2026-03-29T02:30:01.456'],
    'minutes ahead in Warsaw' => ['2026-10-10T14:05'],
    'a day that has not begun' => ['2026-10-11'],
    'not a time' => ['2026-03-01 21:30'],
    'a day that does not exist' => ['2026-02-30'],
    'a time that does not exist' => ['2026-03-01T24:30'],
]);

test('a drop is dated on the user\'s clock too', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    Sanctum::actingAs($user, ['read', 'write']);
    $movie = MediaItem::factory()->movie()->create();

    $this->putJson(route('api.v1.media.status.update', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['status' => 'dropped', 'dropped_at' => '2026-03-01T21:30'])
        ->assertOk();

    $drop = Play::query()->where('user_id', $user->id)->where('outcome', PlayOutcome::Dropped->value)->sole();

    expect($drop->watched_at?->getTimestamp())->toBe(CarbonImmutable::parse('2026-03-01T20:30:00Z')->getTimestamp());
});

test('the calendar ends today even when today starts on another clock', function (string $timezone, string $today) {
    $user = User::factory()->create(['preferences' => ['timezone' => $timezone]]);
    Sanctum::actingAs($user, ['read']);

    foreach ([['to' => $today], ['from' => $today, 'to' => $today], ['days' => 1]] as $window) {
        $this->getJson(route('api.v1.calendar', $window))
            ->assertOk()->assertJsonPath('meta.from', $today)->assertJsonPath('meta.to', $today);
    }
})->with([
    ['America/Los_Angeles', '2026-10-10'],
    ['Pacific/Kiritimati', '2026-10-11'],
]);

test('release and a written New Year’s Day land together on the viewer’s calendar', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'America/Los_Angeles']]);
    Sanctum::actingAs($user, ['read', 'write']);
    $movie = MediaItem::factory()->movie()->create(['release_date' => '2025-01-01']);
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    foreach (['2025-01-01', 'release'] as $date) {
        $this->postJson(route('api.v1.media.plays.store', $at), ['watched_at' => $date])->assertCreated();
    }

    expect($user->plays()->pluck('watched_at')->map->toDateTimeString()->all())
        ->toBe(['2025-01-01 08:00:00', '2025-01-01 08:00:00']);
    $this->getJson(route('api.v1.statistics.show', ['section' => 'activity', 'period' => 2025]))
        ->assertOk()->assertJsonPath('data.completions', 2)->assertJsonPath('data.series.0.counts.0', 2);
});

test('a future release cannot add history or replace an existing completion with a drop', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create(['release_date' => today()->addDays(2)]);
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];
    $play = Play::factory()->for($user)->for($movie, 'mediaItem')->create()->refresh();
    projectLibrary($user);

    $this->postJson(route('api.v1.media.plays.store', $at), ['watched_at' => 'release'])
        ->assertUnprocessable()->assertJsonValidationErrors('watched_at');
    $this->postJson(route('api.v1.media.attempts.store', $at), ['status' => 'completed', 'watched_at' => 'release'])
        ->assertUnprocessable()->assertJsonValidationErrors('watched_at');
    $this->putJson(route('api.v1.media.status.update', $at), ['status' => 'dropped', 'play_id' => $play->id, 'dropped_at' => 'release'])
        ->assertUnprocessable()->assertJsonValidationErrors('dropped_at');

    expect($user->plays()->sole()->getAttributes())->toBe($play->getRawOriginal());
});

test('a release with no known day still falls back to now for a drop only', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create(['release_date' => null]);
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    $this->postJson(route('api.v1.media.plays.store', $at), ['watched_at' => 'release'])
        ->assertUnprocessable()->assertJsonValidationErrors('watched_at');
    $this->putJson(route('api.v1.media.status.update', $at), ['status' => 'dropped', 'dropped_at' => 'release'])->assertOk();

    expect($user->plays()->sole()->watched_at->equalTo(now()))->toBeTrue();
});
