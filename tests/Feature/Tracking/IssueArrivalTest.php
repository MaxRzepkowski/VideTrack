<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\SetFollow;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Media\RefreshTitle;
use App\Actions\Media\ResolveNowPlaying;
use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderException;
use App\Catalog\TitleStore;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Events\Media\MediaEventDetected;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Tasks\TaskName;
use App\Tracking\Surfaces\TodaysReleases;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    enableComicsModule();
});

function readFirstIssue(User $reader): MediaItem
{
    $series = MediaItem::factory()->comic()->create(['title' => 'Signal', 'provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    app(IssueCatalog::class)->refresh($series, [new IssueEntry('100', '0', 'Prelude', 0, '2000-01-01')]);
    app(MarkWatched::class)->execute($reader, $series->children()->sole(), WatchedAt::now());

    return $series;
}

function listedIssues(array $numbers): array
{
    $entries = [];
    foreach ($numbers as $id => $number) {
        $entries[] = ['id' => $id, 'issue_number' => (string) $number, 'name' => 'Signal '.$number];
    }

    return ['status_code' => 1, 'results' => [
        'id' => 42, 'name' => 'Signal', 'count_of_issues' => count($entries), 'issues' => $entries,
    ]];
}

function arrivalPage(array $dates): array
{
    $cards = [];
    foreach ($dates as $id => $date) {
        $cards[] = ['id' => $id, 'volume' => ['id' => 42], 'store_date' => $date];
    }

    return ['status_code' => 1, 'results' => $cards];
}

function refreshIssueArrivals(MediaItem $series): int
{
    return app(ProviderCacheContext::class)->fresh(fn () => app(RefreshTitle::class)->execute($series, 'en'));
}

test('an issue listed tomorrow returns to the reading shelf on its day and rings exactly once', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $tomorrow = today()->addDay()->toDateString();
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1])),
        '*/issues/*' => Http::response(arrivalPage([101 => $tomorrow])),
    ]);
    $reading = app(ResolveNowPlaying::class);
    $pings = app(TodaysReleases::class);
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->exists())->toBeFalse()
        ->and($reading->execute($reader))->toBe([])
        ->and($pings->announce($reader, today()->toDateString()))->toBe(0);

    $this->travel(1)->days();
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);

    expect($reading->execute($reader)[0]->nextPart->ref)->toBe('42:101')
        ->and($pings->announce($reader, $tomorrow))->toBe(1)
        ->and($pings->announce($reader, $tomorrow))->toBe(0)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101');
    Http::assertSentCount(2);
});

test('one page covers multiple late arrivals for all accounts while the tracking matrix controls each bell', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $follower = User::factory()->create();
    $muted = User::factory()->create();
    $paused = User::factory()->create();
    $dropped = User::factory()->create();
    $off = User::factory()->create(['preferences' => ['notify_issues' => false]]);
    foreach ([$muted, $paused, $dropped, $off] as $user) {
        app(MarkWatched::class)->execute($user, $series->children()->sole(), WatchedAt::now());
    }
    app(SetFollow::class)->execute($follower, $series, FollowMode::Follow);
    app(SetFollow::class)->execute($muted, $series, FollowMode::Mute);
    app(SetMediaStatus::class)->execute($paused, $series, MediaUserStatus::OnHold);
    app(DropAttempt::class)->execute($dropped, $series, WatchedAt::now());
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => '500A', 102 => '501'])),
        '*/issues/*' => Http::response(arrivalPage([102 => null, 101 => today()->subDay()->toDateString()])),
    ]);
    expect(refreshIssueArrivals($series))->toBe(4);
    foreach ([$reader, $follower] as $user) {
        expect($user->notifications()->get()->pluck('data.media.ref')->sort()->values()->all())->toBe(['42:101', '42:102']);
    }
    foreach ([$paused, $dropped, $muted, $off] as $user) {
        expect($user->notifications()->exists())->toBeFalse();
    }
    $reading = app(ResolveNowPlaying::class);
    expect($reading->execute($reader)[0]->nextPart->issueNumber)->toBe('500A')
        ->and($reading->execute($off)[0]->nextPart->issueNumber)->toBe('500A')
        ->and($reading->execute($paused))->toBe([])
        ->and($reading->execute($dropped))->toBe([])
        ->and($reading->execute($follower))->toBe([]);
    Http::assertSentCount(2);
});

test('a late listing after today’s run survives an incomplete page and cannot ring twice after a renumbering', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $before = listedIssues([100 => 0, 101 => 1]);
    Http::fake([
        '*/volume/*' => Http::sequence()->push($before)->push($before)
            ->push(listedIssues([100 => 0, 101 => '1B']))->push(listedIssues([100 => 0]))->push($before),
        '*/issues/*' => Http::sequence()->push(arrivalPage([100 => '2025-01-01']))
            ->push(arrivalPage([101 => today()->toDateString()])),
    ]);
    $pings = app(TodaysReleases::class);
    expect($pings->announce($reader, today()->toDateString()))->toBe(0)
        ->and(fn () => refreshIssueArrivals($series))->toThrow(ProviderException::class)
        ->and($series->children()->count())->toBe(1)
        ->and($reader->notifications()->count())->toBe(0)
        ->and(refreshIssueArrivals($series))->toBe(1);
    $reader->notifications()->sole()->delete();
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($pings->announce($reader, today()->toDateString()))->toBe(0)
        ->and($reader->notifications()->count())->toBe(0);
    Http::assertSentCount(7);
});

test('upgrading a legacy count never announces the existing archive', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['title' => 'Signal', 'provider_ref' => '42', 'metadata' => ['issues' => 3]]);
    app(SetFollow::class)->execute($reader, $series, FollowMode::Follow);
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1, 102 => 2])),
        '*/issues/*' => Http::response(arrivalPage([100 => '2000-01-01', 101 => '2000-01-02', 102 => '2000-01-03'])),
    ]);
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->exists())->toBeFalse()
        ->and($series->children()->whereNotNull('release_date')->count())->toBe(3);
    Http::assertSentCount(2);
});

test('a conflicting issue identity cannot transfer history to a different series or leave a partial update', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $another = MediaItem::factory()->comic()->create(['provider_ref' => '92']);
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($another, [new IssueEntry('101', '1', 'Elsewhere', 0)]);
    expect(fn () => $catalog->refresh($series, [new IssueEntry('103', '0', 'Changed', 0), new IssueEntry('101', '1', 'Conflict', 1)]))
        ->toThrow(ProviderException::class);
    expect($series->children()->sole()->provider_ref)->toBe('42:100')
        ->and($series->children()->sole()->plays()->sole()->user_id)->toBe($reader->id)
        ->and($another->children()->sole()->provider_ref)->toBe('92:101');
    Http::assertNothingSent();
});

test('saving a newly discovered issue for one reader before refresh does not silence another reader', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $early = User::factory()->create();
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1])),
        '*/issue/4000-101/*' => Http::response(['status_code' => 1, 'results' => ['id' => 101, 'volume' => ['id' => 42]]]),
        '*/issues/*' => Http::response(arrivalPage([101 => null])),
    ]);
    $issue = app(TitleStore::class)->persist('issue', '42:101', 'en');
    app(MarkWatched::class)->execute($early, $issue, WatchedAt::now());

    expect($series->children()->count())->toBe(2)
        ->and($reader->notifications()->exists())->toBeFalse()
        ->and(refreshIssueArrivals($series))->toBe(1)
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101')
        ->and($early->notifications()->exists())->toBeFalse();
});

test('a count before the full index preserves old reads and a corrected earlier release is picked up once', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['title' => 'Signal', 'provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    Play::factory()->for($reader)->for($series, 'mediaItem')->create(['amount' => null]);
    projectLibrary($reader);
    $full = listedIssues([100 => 0, 101 => 1]);
    $partial = $full;
    unset($partial['results']['issues']);
    Http::fake([
        '*/volume/*' => Http::sequence()->push($partial)->push($full)->push($full)->push($full),
        '*/issues/*' => Http::sequence()
            ->push(arrivalPage([101 => today()->addDay()->toDateString()]))
            ->push(arrivalPage([100 => '2000-01-01', 101 => today()->subDay()->toDateString()])),
    ]);
    $shelf = app(ResolveNowPlaying::class);
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and($series->children()->count())->toBe(0)
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($shelf->execute($reader))->toBe([])
        ->and(refreshIssueArrivals($series))->toBe(1)
        ->and($shelf->execute($reader)[0]->nextPart->ref)->toBe('42:101')
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101');
    Http::assertSentCount(6);
});

test('a late listing after the server morning run keeps the bell even if the local shelf opens later', function () {
    $this->travelTo(now('UTC')->setDate(2026, 10, 10)->setTime(6, 0));
    $reader = User::factory()->create(['preferences' => ['timezone' => 'America/Los_Angeles']]);
    $series = readFirstIssue($reader);
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1])),
        '*/issues/*' => Http::response(arrivalPage([101 => today()->toDateString()])),
    ]);
    $shelf = app(ResolveNowPlaying::class);
    expect(app(TodaysReleases::class)->announce($reader, today()->toDateString()))->toBe(0)
        ->and(refreshIssueArrivals($series))->toBe(1)
        ->and($shelf->execute($reader))->toBe([]);
    $this->travel(2)->hours();
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);

    expect($shelf->execute($reader)[0]->nextPart->ref)->toBe('42:101')
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->count())->toBe(1);
});

test('a failed delivery can retry a discovered issue without sending it twice to other readers', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $other = User::factory()->create();
    app(SetFollow::class)->execute($other, $series, FollowMode::Follow);
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1])),
        '*/issues/*' => Http::response(arrivalPage([101 => null])),
    ]);
    Exceptions::fake();
    $interrupted = true;
    Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$interrupted, $reader) {
        if ($interrupted && $event->notifiable->is($reader)) {
            throw new RuntimeException('Delivery interrupted.');
        }
    });
    expect(refreshIssueArrivals($series))->toBe(1)
        ->and($reader->notifications()->count())->toBe(0)
        ->and($other->notifications()->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'Delivery interrupted.');

    $interrupted = false;
    expect(refreshIssueArrivals($series))->toBe(1)
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->count())->toBe(1)
        ->and($other->notifications()->count())->toBe(1);
    Http::assertSentCount(5);
});

test('a followed series confirmed empty announces its very first issue', function () {
    $reader = User::factory()->create();
    Http::fake([
        '*/volume/*' => Http::sequence()->push(listedIssues([]))->push(listedIssues([100 => 0])),
        '*/issues/*' => Http::response(arrivalPage([100 => null])),
    ]);
    $series = app(TitleStore::class)->persist('comic', '42', 'en');
    app(SetFollow::class)->execute($reader, $series, FollowMode::Follow);
    expect(refreshIssueArrivals($series))->toBe(1)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:100');
    Http::assertSentCount(3);
});

test('the scheduled refresh, overnight projection and morning notification agree over two days', function () {
    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(3, 59));
    $reader = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $series = readFirstIssue($reader);
    $shelf = app(ResolveNowPlaying::class);
    $day = today()->addDay()->toDateString();
    Http::fake([
        '*/volumes/*' => Http::response(['status_code' => 1, 'results' => []]),
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1])),
        '*/issues/*' => Http::response(arrivalPage([101 => $day])),
    ]);
    $this->travel(1)->minute();
    runScheduledTask(TaskName::RefreshCatalog->value);
    expect($series->children()->count())->toBe(2)
        ->and($reader->notifications()->exists())->toBeFalse()
        ->and($shelf->execute($reader))->toBe([]);
    $this->travel(90)->minutes();
    runScheduledTask(TaskName::NotifyReleases->value);
    expect($reader->notifications()->count())->toBe(0);
    $this->travelTo(today()->addDay()->setTime(0, 5));
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);
    expect($shelf->execute($reader)[0]->nextPart->ref)->toBe('42:101');
    $this->travelTo(today()->setTime(4, 0));
    runScheduledTask(TaskName::RefreshCatalog->value);
    expect($reader->notifications()->exists())->toBeFalse();
    $this->travel(90)->minutes();
    runScheduledTask(TaskName::NotifyReleases->value);
    runScheduledTask(TaskName::NotifyReleases->value);
    expect($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101');
    Http::assertSentCount(5);
});

test('a pending issue first seen before release can disappear for its release day and still ring once on return', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $day = today()->addDay()->toDateString();
    $full = listedIssues([100 => 0, 101 => 1]);
    $gap = listedIssues([100 => 0]);
    Http::fake([
        '*/volume/*' => Http::sequence()->push($full)->push($gap)->push($full)->push($gap)->push($full),
        '*/issues/*' => Http::response(arrivalPage([101 => $day])),
    ]);
    expect(refreshIssueArrivals($series))->toBe(0);
    $this->travel(1)->days();
    expect(refreshIssueArrivals($series))->toBe(0);
    runScheduledTask(TaskName::NotifyReleases->value);
    expect($reader->notifications()->exists())->toBeFalse();
    Http::assertSentCount(3);

    $this->travel(1)->days();
    expect(refreshIssueArrivals($series))->toBe(1)
        ->and(app(ResolveNowPlaying::class)->execute($reader)[0]->nextPart->ref)->toBe('42:101')
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and(refreshIssueArrivals($series))->toBe(0)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101');
    Http::assertSentCount(7);
});

test('successful morning notifications do not replay for a new follower the next day', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $day = today()->addDay()->toDateString();
    $future = today()->addDays(3)->toDateString();
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1, 102 => 2])),
        '*/issues/*' => Http::response(arrivalPage([101 => $day, 102 => $future])),
    ]);
    expect(refreshIssueArrivals($series))->toBe(0);
    $this->travel(1)->days();
    runScheduledTask(TaskName::NotifyReleases->value);
    expect($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101');

    $later = User::factory()->create();
    app(SetFollow::class)->execute($later, $series, FollowMode::Follow);
    $this->travel(1)->days();
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and($later->notifications()->exists())->toBeFalse();
    $this->travel(1)->days();
    expect(refreshIssueArrivals($series))->toBe(2)
        ->and($later->notifications()->sole()->data['media']['ref'])->toBe('42:102')
        ->and($reader->notifications()->count())->toBe(2);
});

test('saving an issue before refresh checks the sale date of its new siblings before adding them to the shelf', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $day = today()->addDay()->toDateString();
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1, 102 => 2])),
        '*/issue/4000-101/*' => Http::response(['status_code' => 1, 'results' => ['id' => 101, 'volume' => ['id' => 42]]]),
        '*/issues/*' => Http::response(arrivalPage([101 => null, 102 => $day])),
    ]);
    $issue = app(TitleStore::class)->persist('issue', '42:101', 'en');
    app(MarkWatched::class)->execute($reader, $issue, WatchedAt::now());
    $shelf = app(ResolveNowPlaying::class);

    expect($shelf->execute($reader))->toBe([])
        ->and($series->children()->where('provider_ref', '42:102')->sole()->release_date->toDateString())->toBe($day);
    $this->travel(1)->days();
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);

    expect($shelf->execute($reader)[0]->nextPart->ref)->toBe('42:102');
    Http::assertSentCount(3);
});

test('an issue withdrawn during the morning run still reaches the second reader after it returns', function () {
    $reader = User::factory()->create();
    $series = readFirstIssue($reader);
    $other = User::factory()->create();
    app(SetFollow::class)->execute($other, $series, FollowMode::Follow);
    $day = today()->addDay()->toDateString();
    Http::fake([
        '*/volume/*' => Http::response(listedIssues([100 => 0, 101 => 1])),
        '*/issues/*' => Http::response(arrivalPage([101 => $day])),
    ]);
    expect(refreshIssueArrivals($series))->toBe(0);
    $interrupted = false;
    Event::listen(MediaEventDetected::class, function () use ($series, &$interrupted) {
        if (! $interrupted) {
            $interrupted = true;
            app(IssueCatalog::class)->refresh($series, [new IssueEntry('100', '0', 'Prelude', 0, '2000-01-01')]);
        }
    });
    $this->travel(1)->days();
    runScheduledTask(TaskName::NotifyReleases->value);
    expect($reader->notifications()->count() + $other->notifications()->count())->toBe(1);

    $this->travel(1)->days();
    expect(refreshIssueArrivals($series))->toBe(1)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:101')
        ->and($other->notifications()->sole()->data['media']['ref'])->toBe('42:101');
});

test('following a volume without opening it discovers an upcoming issue beyond the first page', function () {
    $reader = User::factory()->create();
    $tomorrow = today()->addDay()->toDateString();
    $numbers = array_combine(range(100, 200), range(0, 100));
    $dates = array_fill_keys(range(101, 199), '2000-01-01') + [200 => $tomorrow];
    Http::fake([
        '*/volume/*' => Http::response(listedIssues($numbers)),
        '*/issues/*' => Http::sequence()->push(arrivalPage($dates))->push(arrivalPage([100 => '2000-01-01'])),
    ]);
    $this->actingAs($reader)->putJson(route('ui.media.follow.update', ['type' => 'comic', 'ref' => '42']), ['mode' => 'follow'])->assertOk();
    $series = MediaItem::query()->where('type', 'comic')->sole();
    app()->forgetScopedInstances();
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and($series->children()->where('source_id', '200')->sole()->release_date->toDateString())->toBe($tomorrow)
        ->and($reader->notifications()->count())->toBe(0);
    $this->travel(1)->days();
    app()->forgetScopedInstances();
    expect(refreshIssueArrivals($series))->toBe(0)
        ->and(app(TodaysReleases::class)->announce($reader, $tomorrow))->toBe(1)
        ->and(app(TodaysReleases::class)->announce($reader, $tomorrow))->toBe(0)
        ->and($reader->notifications()->sole()->data['media']['ref'])->toBe('42:200');
    Http::assertSentCount(5);
});

test('manual volume refresh loads only the selected gallery and keeps other arrivals pending', function (int $ttl, bool $stored) {
    config(['tracker.comicvine.cache.details' => $ttl]);
    $reader = User::factory()->create();
    if ($stored) {
        readFirstIssue($reader);
    }
    $numbers = array_combine(range(100, 301), range(0, 201));
    Http::fake([
        '*/volume/*' => Http::response(listedIssues($numbers)),
        '*/issues/*' => Http::response(arrivalPage([301 => '2000-01-01', 300 => '2000-01-01'])),
    ]);
    $target = ['type' => 'comic', 'ref' => '42'];
    $this->actingAs($reader)->from(route('title.details', $target + ['number' => '201']))
        ->post(route('media.refresh'), $target)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->url(route('title.details', $target + ['number' => '201'], absolute: false))
            ->where('issuePage.cards.1.ref', '42:301')->where('issuePage.cards.1.releaseDate', '2000-01-01'));
    Http::assertSentCount(2);
    expect(MediaItem::query()->where('type', 'issue')->count())->toBe(202)
        ->and($reader->notifications()->exists())->toBeFalse()
        ->and(DB::table('issue_release_checks')->exists())->toBe($stored);
})->with([0, 3600])->with([true, false]);
