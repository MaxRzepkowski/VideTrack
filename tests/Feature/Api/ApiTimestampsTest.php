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
