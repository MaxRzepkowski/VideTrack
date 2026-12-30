<?php

use App\Actions\Library\SyncListMembership;
use App\Actions\Users\IssueCalendarToken;
use App\Models\MediaItem;
use App\Models\User;
use App\Tracking\Releases\ReleaseEntry;
use App\Tracking\Surfaces\CalendarDays;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/** Watchlists a factory-built show so the calendar surfaces its episodes. */
function watchlistShow(User $user, string $title, string $date, array $numbers): MediaItem
{
    $show = MediaItem::factory()->show()->create(['title' => $title]);
    $season = MediaItem::factory()->season($show, 1)->create();

    foreach ($numbers as $number) {
        MediaItem::factory()->episode($season, $number, $date)->create();
    }

    app(SyncListMembership::class)->execute($user, $show, [$user->watchlist()->id]);

    return $show;
}

test("a day's episodes are grouped by show, then episode number", function () {
    $user = User::factory()->create();
    $date = today()->addDays(3)->toDateString();

    // Bravo created before Alpha to prove it is sorted, not insertion order.
    watchlistShow($user, 'Bravo', $date, [1, 2]);
    watchlistShow($user, 'Alpha', $date, [1, 2]);

    $days = app(CalendarDays::class)->range($user, today()->toDateString(), today()->addDays(10)->toDateString());
    $day = collect($days)->firstWhere('date', $date);

    $order = array_map(fn (ReleaseEntry $e) => $e->showTitle.' E'.$e->media->number, $day->entries);

    expect($order)->toBe(['Alpha E1', 'Alpha E2', 'Bravo E1', 'Bravo E2']);
});

test('range includes past releases too', function () {
    $user = User::factory()->create();
    watchlistShow($user, 'Past Show', today()->subDays(5)->toDateString(), [1]);

    $days = app(CalendarDays::class)->range($user, today()->subDays(10)->toDateString(), today()->toDateString());

    expect(collect($days)->pluck('date'))->toContain(today()->subDays(5)->toDateString());
});

test('the calendar page renders the month with the addresses of its feeds', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/calendar')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Calendar')
            ->has('month')
            ->where('feedUrl', route('calendar.feed', ['token' => $user->calendarToken()]))
            ->where('rssUrl', route('calendar.rss', ['token' => $user->calendarToken()])));
});

test('the month spans the month itself and steps by months', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/calendar?date=2026-07-15')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('anchor', '2026-07-01')
            ->where('prev', '2026-06-01')
            ->where('next', '2026-08-01')
            ->where('month.month', '2026-07-01')
            ->where('month.start', '2026-07-01')
            ->where('month.end', '2026-07-31'));
});

test('the month carries its own releases and none of a neighbouring month', function () {
    $user = User::factory()->create();

    // The view lays the days out in reading order, so 30 June has no cell in
    // July — it belongs to June's own page.
    watchlistShow($user, 'Alpha', '2026-06-30', [1]);
    watchlistShow($user, 'Bravo', '2026-07-01', [1]);

    $this->actingAs($user)->get('/calendar?date=2026-07-20')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('month.days', 1)
            ->where('month.days.0.date', '2026-07-01'));
});

test('the public ical feed keeps a plain date beside a UTC broadcast on a clock change day', function (string $zone, string $local) {
    instanceTimezone($zone);
    $user = User::factory()->create(['preferences' => ['timezone' => 'America/Los_Angeles']]);

    $show = MediaItem::factory()->show()->create(['title' => 'Alpha']);
    $season = MediaItem::factory()->season($show, 1)->create();
    $day = MediaItem::factory()->episode($season, 1, '2026-10-25')->create();
    $slot = MediaItem::factory()->episode($season, 2, '2026-10-25')->create(['release_time' => $local, 'runtime' => null]);
    $spring = MediaItem::factory()->episode($season, 3, '2027-03-28')->create([
        'release_time' => CarbonImmutable::parse('2027-03-28T00:45:00Z')->setTimezone($zone),
        'runtime' => 42,
    ]);
    app(SyncListMembership::class)->execute($user, $show, [$user->watchlist()->id]);

    $token = $user->calendarToken();

    $response = $this->get(route('calendar.feed', ['token' => $token]));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/calendar');

    $body = $response->getContent();

    $events = icalEvents($body);
    expect($body)->toContain('BEGIN:VCALENDAR', 'Alpha')->not->toContain('TZID:Europe/Warsaw')
        ->and($events)->toHaveCount(3)
        ->and($events["episode-item{$day->id}--2026-10-25@videtrack"])->toContain('DTSTART;VALUE=DATE:20261025')
        ->and($events["episode-item{$slot->id}--2026-10-25@videtrack"])->toContain('DTSTART:20261025T021500Z', 'DTEND:20261025T031500Z')
        ->and($events["episode-item{$spring->id}--2027-03-28@videtrack"])->toContain('DTSTART:20270328T004500Z', 'DTEND:20270328T012700Z');
})->with([
    ['UTC', '2026-10-25 02:15:00'],
    ['Europe/Warsaw', '2026-10-25 03:15:00'],
]);

test('the ical feed 404s on an unknown token', function () {
    $this->get('/calendar/deadbeef.ics')->assertNotFound();
});

test('a newly issued feed token replaces the one before', function () {
    $user = User::factory()->create();
    $old = $user->calendarToken();

    $new = app(IssueCalendarToken::class)->execute($user);

    expect($new)->toHaveLength(48)->not->toBe($old)
        ->and($user->fresh()->calendarToken())->toBe($new);

    $this->get("/calendar/{$old}.ics")->assertNotFound();
    $this->get("/calendar/{$new}.ics")->assertOk();
});

test("the calendar opens on the viewer's own today and month", function () {
    // The last noon of October in Greenwich is the 1st of November on Kiritimati.
    $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00', 'UTC'));
    $user = User::factory()->create(['preferences' => ['timezone' => 'Pacific/Kiritimati']]);

    $this->actingAs($user)->get(route('calendar'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('today', '2026-11-01')->where('anchor', '2026-11-01'));
});
