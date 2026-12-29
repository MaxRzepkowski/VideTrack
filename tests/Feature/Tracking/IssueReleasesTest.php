<?php

use App\Enums\FollowMode;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Tracking\Data\CountdownFilters;
use App\Tracking\Releases\IssueReleases;
use App\Tracking\Releases\ReleaseFeed;
use App\Tracking\Surface;
use App\Tracking\Surfaces\CalendarDays;
use App\Tracking\Surfaces\Countdowns;
use App\Tracking\Surfaces\FeedItems;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
});

function trackedComic(User $user): MediaItem
{
    $series = MediaItem::factory()->comic()->create([
        'provider_ref' => '42', 'title' => 'The Signal', 'release_date' => today(),
    ]);
    Follow::factory()->for($user)->for($series, 'mediaItem')->create(['mode' => FollowMode::Follow]);

    return $series;
}

function datedIssue(MediaItem $series, int $position, string $printed, ?string $date, ?string $title = null): MediaItem
{
    $id = (string) (800 + $position);

    return MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $series->id, 'provider_ref' => $series->provider_ref.':'.$id, 'source_id' => $id,
        'title' => $title ?? '#'.$printed, 'number' => $position, 'release_date' => $date,
        'poster_path' => '/cover.jpg', 'metadata' => ['issueNumber' => $printed],
    ]);
}

test('calendar and countdowns share issue dates and preserve the printed number independently of the order', function () {
    $user = User::factory()->create();
    $series = trackedComic($user);
    $tomorrow = today()->addDay()->toDateString();
    datedIssue($series, 4, '501', $tomorrow);
    $next = datedIssue($series, 3, '500A', $tomorrow, 'Return');
    datedIssue($series, 1, '0', null);
    datedIssue($series, 2, '500', today()->toDateString())->update(['gone_at' => now()]);
    datedIssue($series, 5, '502', today()->addWeek()->toDateString());

    $days = app(CalendarDays::class)->range($user, today()->toDateString(), $tomorrow);
    expect($days)->toHaveCount(1)
        ->and($days[0]->date)->toBe($tomorrow)
        ->and($days[0]->entries)->toHaveCount(2);
    [$first, $second] = $days[0]->entries;
    expect($first->isPart())->toBeTrue()
        ->and($first->isIssue())->toBeTrue()
        ->and($first->opensSeason())->toBeFalse()
        ->and($first->showTitle)->toBe($series->title)
        ->and($first->media->issueNumber)->toBe('500A')
        ->and($first->media->sourceId)->toBe($next->source_id)
        ->and($first->media->ref)->toBe($next->provider_ref)
        ->and($second->media->issueNumber)->toBe('501');

    $countdowns = app(Countdowns::class)->of($user);
    $matches = $countdowns->matching(new CountdownFilters(type: 'comic', q: '#500A'));
    expect($countdowns->counts())->toBe(['comic' => 1])
        ->and($matches)->toHaveCount(1)
        ->and($matches[0]->showTitle)->toBe($series->title)
        ->and($matches[0]->media->ref)->toBe($next->provider_ref);
    Http::assertNothingSent();
});

test('calendar and countdown clients get the same issue identity and series title', function () {
    $reader = apiUser(['read']);
    $series = trackedComic($reader);
    $issue = datedIssue($series, 1, '500A', today()->addDay()->toDateString(), 'Return');

    $this->getJson(route('api.v1.calendar'))
        ->assertOk()
        ->assertJsonPath('data.0.entries.0.showTitle', $series->title)
        ->assertJsonPath('data.0.entries.0.media.ref', $issue->provider_ref)
        ->assertJsonPath('data.0.entries.0.media.extra.issueNumber', '500A');
    $this->getJson(route('api.v1.countdowns', ['type' => 'comic', 'q' => '#500A']))
        ->assertOk()
        ->assertJsonPath('data.0.showTitle', $series->title)
        ->assertJsonPath('data.0.media.ref', $issue->provider_ref)
        ->assertJsonPath('data.0.media.extra.issueNumber', '500A');
    Http::assertNothingSent();
});

test('an issue links to its own page and cover in calendar subscriptions without doubling a missing title', function () {
    $user = User::factory()->create();
    $series = trackedComic($user);
    $part = datedIssue($series, 1, '0', today()->toDateString());
    $items = app(FeedItems::class);
    $entry = IssueReleases::entry($part, $series);
    expect($items->title($entry))->toBe('The Signal #0')
        ->and($items->cover($entry))->toContain('/cover.jpg');
    $tomorrow = datedIssue($series, 2, '500A', today()->addDay()->toDateString(), 'Return');
    $token = $user->calendarToken();
    $rss = rssItems($this->get(route('calendar.rss', ['token' => $token, 'scope' => 'all', 'types' => 'comic']))->assertOk()->getContent());
    $ics = $this->get(route('calendar.feed', ['token' => $token, 'scope' => 'all', 'types' => 'comic']))->assertOk()->getContent();
    $link = route('issue.details', ['ref' => $series->provider_ref, 'issue' => $tomorrow->source_id], false);

    expect($rss)->toHaveCount(2)
        ->and((string) $rss[0]->title)->toContain('The Signal #500A – Return')
        ->and((string) $rss[0]->link)->toEndWith($link)
        ->and($ics)->toContain('SUMMARY:The Signal #500A – Return', $link, (string) $rss[0]->guid)
        ->not->toContain('S00E');
    Http::assertNothingSent();
});

test('only alerts omit read and skipped issues, separately for each reader', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $series = trackedComic($user);
    $today = today()->toDateString();
    $first = datedIssue($series, 1, '0', $today);
    $second = datedIssue($series, 2, '1', $today);
    $third = datedIssue($series, 3, '2', $today);
    Play::factory()->for($user)->for($first, 'mediaItem')->create();
    Play::factory()->for($user)->for($second, 'mediaItem')->dropped()->create();
    Play::factory()->for($other)->for($third, 'mediaItem')->create();
    projectEveryLibrary();

    $settled = IssueReleases::settled([$user->id, $other->id], [$first->id, $second->id, $third->id]);
    $feed = app(ReleaseFeed::class);
    expect($settled[$user->id])->toEqual([$first->id => true, $second->id => true])
        ->and($settled[$other->id])->toBe([$third->id => true])
        ->and($feed->entries($user, Surface::Notifications, $today, $today)->sole()->itemId)->toBe($third->id)
        ->and($feed->entries($user, Surface::Calendar, $today, $today))->toHaveCount(3);
    Http::assertNothingSent();
});
