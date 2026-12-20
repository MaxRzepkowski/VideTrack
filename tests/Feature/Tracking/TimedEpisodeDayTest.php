<?php

use App\Actions\Library\SyncListMembership;
use App\Enums\FollowMode;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\User;
use App\Tracking\Surfaces\CalendarDays;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/** A watchlisted show whose episode airs on `$date`, with a broadcast slot at `$slot` on the instance's clock or none. */
function showWithSlot(User $user, string $title, string $date, ?string $slot): MediaItem
{
    $show = MediaItem::factory()->show()->create(['title' => $title]);
    $season = MediaItem::factory()->season($show, 1)->create();
    MediaItem::factory()->episode($season, 1, $date)->create(['release_time' => $slot]);
    app(SyncListMembership::class)->execute($user, $show, [$user->watchlist()->id]);

    return $show;
}

function viewerIn(string $timezone): User
{
    return User::factory()->create(['preferences' => ['timezone' => $timezone]]);
}

/** @return list<string> */
function daysOnCalendar(User $user, string $from, string $to): array
{
    return array_map(fn ($day): string => $day->date, app(CalendarDays::class)->range($user, $from, $to));
}

// Monday 2026-10-12, 21:00 in New York: Tuesday 01:00 in UTC, 03:00 in Warsaw.

test("a timed episode stands on the viewer's day of its slot, an untimed one on its date", function () {
    $warsaw = viewerIn('Europe/Warsaw');
    showWithSlot($warsaw, 'Alpha', '2026-10-12', '2026-10-13 01:00:00');
    $newYork = viewerIn('America/New_York');
    showWithSlot($newYork, 'Alpha', '2026-10-12', '2026-10-13 01:00:00');
    showWithSlot($newYork, 'Bravo', '2026-10-14', null);

    expect(daysOnCalendar($warsaw, '2026-10-11', '2026-10-15'))->toBe(['2026-10-13'])
        ->and(daysOnCalendar($newYork, '2026-10-11', '2026-10-15'))->toBe(['2026-10-12', '2026-10-14']);
});

test("a slot past midnight on a month's last day belongs to the month of the viewer's day", function () {
    $newYork = viewerIn('America/New_York');
    showWithSlot($newYork, 'Alpha', '2026-10-31', '2026-11-01 01:00:00');
    $warsaw = viewerIn('Europe/Warsaw');
    showWithSlot($warsaw, 'Alpha', '2026-10-31', '2026-11-01 01:00:00');

    $monthDays = function (User $user, string $date): array {
        $days = [];
        $this->actingAs($user)->get(route('calendar', ['date' => $date]))
            ->assertInertia(function (Assert $page) use (&$days): void {
                $days = array_column($page->toArray()['props']['month']['days'], 'date');
            });

        return $days;
    };

    expect($monthDays($newYork, '2026-10-15'))->toBe(['2026-10-31'])
        ->and($monthDays($newYork, '2026-11-15'))->toBe([])
        ->and($monthDays($warsaw, '2026-10-15'))->toBe([])
        ->and($monthDays($warsaw, '2026-11-15'))->toBe(['2026-11-01']);
});

test("countdowns order a timed episode by the viewer's day of it", function () {
    $order = function (User $user): array {
        $titles = [];
        $this->actingAs($user)->get(route('countdowns'))
            ->assertInertia(function (Assert $page) use (&$titles): void {
                $titles = array_map(fn (array $entry): string => $entry['showTitle'] ?? $entry['media']['title'], $page->toArray()['props']['entries']);
            });

        return $titles;
    };

    $warsaw = viewerIn('Europe/Warsaw');
    showWithSlot($warsaw, 'Bravo', '2026-10-12', '2026-10-13 01:00:00');
    showWithSlot($warsaw, 'Alpha', '2026-10-13', null);
    $newYork = viewerIn('America/New_York');
    showWithSlot($newYork, 'Bravo', '2026-10-12', '2026-10-13 01:00:00');
    showWithSlot($newYork, 'Alpha', '2026-10-13', null);

    // In Warsaw both are Tuesday's, the one without an hour first; in New York the slot is Monday's.
    expect($order($warsaw))->toBe(['Alpha', 'Bravo'])
        ->and($order($newYork))->toBe(['Bravo', 'Alpha']);
});

test("the RSS item is dated on the viewer's day, and its id and the iCal UID stay on the episode's own date", function () {
    $warsaw = viewerIn('Europe/Warsaw');
    showWithSlot($warsaw, 'Alpha', '2026-10-12', '2026-10-13 01:00:00');
    $token = $warsaw->calendarToken();

    $items = rssItems($this->get(route('calendar.rss', ['token' => $token, 'scope' => 'all']))->getContent());
    $ics = $this->get(route('calendar.feed', ['token' => $token, 'scope' => 'all']))->getContent();

    expect($items)->toHaveCount(1)
        ->and((string) $items[0]->title)->toContain(CarbonImmutable::parse('2026-10-13')->locale('en')->isoFormat('LL'))
        ->and((string) $items[0]->guid)->toEndWith('-2026-10-12@videtrack')
        ->and($ics)->toContain('-2026-10-12@videtrack')
        ->toContain('DTSTART:20261013T010000Z');
});

test("today's ping tells of a timed episode on the viewer's day of it, not the day before", function () {
    instanceTimezone('Europe/Warsaw');
    $user = viewerIn('Europe/Warsaw');
    $show = showWithSlot($user, 'Alpha', '2026-10-12', '2026-10-13 03:00:00');
    Follow::factory()->create(['user_id' => $user->id, 'media_item_id' => $show->id, 'mode' => FollowMode::Follow]);

    $this->travelTo(CarbonImmutable::parse('2026-10-12 05:30'));
    runNotifyReleases();
    expect($user->notifications()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-10-13 05:30'));
    runNotifyReleases();
    expect($user->notifications()->count())->toBe(1);
});
