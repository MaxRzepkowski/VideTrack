<?php

use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Entries without a date on the profile and in the statistics: they belong to
 * the whole history, and to no day of it.
 */

/** A viewer in Warsaw with one dated film, one dated by its day alone and two without a date. */
function viewerWithUndatedFilms(): User
{
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $film = fn (string $title) => MediaItem::factory()->movie()->create(['title' => $title, 'runtime' => 100]);

    Play::factory()->for($user)->for($film('Heat'), 'mediaItem')->create(['watched_at' => null]);
    Play::factory()->for($user)->for($film('Ronin'), 'mediaItem')->create(['watched_at' => '2025-03-03 20:30:00']);
    Play::factory()->for($user)->for($film('Alien'), 'mediaItem')->onDay('2025-06-07')->create();
    Play::factory()->for($user)->for($film('Dune'), 'mediaItem')->create(['watched_at' => null]);
    projectLibrary($user);

    return $user;
}

test('the history ends with what has no date, as one group', function () {
    $user = viewerWithUndatedFilms();

    $this->actingAs($user)
        ->get(route('users.history', ['user' => $user->username]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('entries', 4)
            ->where('entries.0.day', '2025-06-07')
            // A bare day is shown from its start.
            ->where('entries.0.at', fn (string $at): bool => now()->parse($at)->equalTo('2025-06-07T00:00:00+02:00'))
            ->where('entries.1.day', '2025-03-03')
            ->where('entries.2.media.title', 'Dune')
            ->where('entries.2.day', '')
            ->where('entries.2.at', null)
            ->where('entries.3.media.title', 'Heat')
            ->where('pagination.total', 4));
});

test('a span of days leaves out what has no date', function (array $span) {
    $user = viewerWithUndatedFilms();

    $this->actingAs($user)
        ->get(route('users.history', ['user' => $user->username, ...$span]))
        ->assertInertia(fn (Assert $page) => $page->where('entries', fn ($entries): bool => collect($entries)->pluck('media.title')->all() === ['Alien', 'Ronin']));
})->with([
    'from a day' => [['from' => '2000-01-01']],
    'to a day' => [['to' => '2026-01-01']],
]);

test('shows watched without a date close the history of shows', function () {
    $user = User::factory()->create();
    [$undated, $dated] = [makeShowTree([1 => ['2020-01-01']]), makeShowTree([1 => ['2020-01-01']])];
    Play::factory()->for($user)->for(episodeOf($undated, 1, 1), 'mediaItem')->create(['watched_at' => null]);
    Play::factory()->for($user)->for(episodeOf($dated, 1, 1), 'mediaItem')->create(['watched_at' => '2025-01-01 20:00:00']);
    projectLibrary($user);

    $this->actingAs($user)
        ->get(route('users.history', ['user' => $user->username, 'type' => 'show']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('entries.0.media.ref', $dated->provider_ref)
            ->where('entries.1.media.ref', $undated->provider_ref)
            ->where('entries.1.at', null)
            ->where('entries.1.day', ''));
});

test('the whole history counts what has no date, a year does not', function () {
    $user = viewerWithUndatedFilms();

    $this->actingAs($user)
        ->get(route('statistics', ['period' => 'all']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('page.titles.completed.total', 4)
            ->where('page.tiles.movie.amount', 400)
            ->where('page.summary.activeDays', 2)
            ->where('page.years', [2025])
            ->where('page.earliest', '2025-03-03')
            ->where('page.first.media.title', 'Ronin')
            ->where('page.last.media.title', 'Alien'));

    $this->actingAs($user)
        ->get(route('statistics', ['period' => 2025]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('page.titles.completed.total', 2)
            ->where('page.tiles.movie.amount', 200));
});

test('no day, hour or record comes from an entry without one', function () {
    $user = viewerWithUndatedFilms();

    $this->actingAs($user)
        ->get(route('statistics', ['period' => 'all']))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload
            ->where('activity.completions', 4)
            ->where('activity.busiestDay', ['day' => '2025-03-03', 'count' => 1])
            // Only Ronin has an hour: Alien is known by its day alone.
            ->where('activity.hours', fn ($hours): bool => collect($hours)->filter()->all() === [21 => 1])
            ->where('activity.weekdays', [1, 0, 0, 0, 0, 1, 0])));
});

test('a history without a single date still opens', function () {
    $user = User::factory()->create();
    Play::factory()->for($user)->for(MediaItem::factory()->movie(), 'mediaItem')->create(['watched_at' => null]);
    projectLibrary($user);

    $this->actingAs($user)
        ->get(route('statistics', ['period' => 'all']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('page.titles.completed.total', 1)
            ->where('page.earliest', null)
            ->where('page.first', null)
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('activity.busiestDay', null)->etc()));
});
