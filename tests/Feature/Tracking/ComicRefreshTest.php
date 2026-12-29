<?php

use App\Actions\Library\BackfillIssueReads;
use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\SetFollow;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Library\StartRewatch;
use App\Actions\Library\UndoDrop;
use App\Actions\Library\UnmarkWatched;
use App\Actions\Media\RefreshTitle;
use App\Actions\Media\ResolveNowPlaying;
use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleStatus;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Jobs\EnrichShowSchedule;
use App\Library\Data\IssueReadMapping;
use App\Library\WatchedAt;
use App\Models\Follow;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Tasks\RefreshRoots;
use App\Tracking\MetadataChanges;
use App\Tracking\Releases\IssueReleases;
use App\Tracking\Releases\ReleaseFeed;
use App\Tracking\Surface;
use App\Tracking\Surfaces\TodaysReleases;
use App\Tracking\TrackedAudience;
use App\Tracking\TrackedTitles;
use App\Tracking\TrackingSource;
use App\Tracking\UpcomingTitleWindow;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    enableComicsModule();
});

test('a printed number only appears in the issue card extras on the wire', function () {
    $series = new MediaSummary(type: 'comic', ref: '42', provider: 'comicvine', title: 'Signal');
    $issue = new MediaSummary(type: 'issue', ref: '42:99', provider: 'comicvine', title: 'Prelude', number: 1, issueNumber: '0');

    expect($series->jsonSerialize())->not->toHaveKey('issueNumber')
        ->and($series->wireExtra())->not->toHaveKey('issueNumber')
        ->and($issue->jsonSerialize())->not->toHaveKey('issueNumber')
        ->and($issue->wireExtra()['issueNumber'])->toBe('0');
});

test('one volume refresh reopens a finished series without announcing a new TV season', function () {
    Queue::fake([EnrichShowSchedule::class]);
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['title' => 'Signal', 'provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    $first = MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $series->id, 'provider_ref' => '42:101',
        'number' => 1, 'source_id' => '101', 'metadata' => ['issueNumber' => '0'],
    ]);
    app(MarkWatched::class)->execute($reader, $first, WatchedAt::now());
    Follow::factory()->for($reader)->for($series, 'mediaItem')->create(['mode' => FollowMode::Follow]);
    $reading = fn () => app(ResolveNowPlaying::class)->execute($reader);
    expect($reading())->toBe([]);

    Http::fake([
        '*/volume/4050-42/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'name' => 'Signal', 'count_of_issues' => 2,
            'issues' => [
                ['id' => 101, 'issue_number' => '0', 'name' => 'Prelude'],
                ['id' => 201, 'issue_number' => '500A', 'name' => 'Return'],
            ],
        ]]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [[
            'id' => 201, 'volume' => ['id' => 42], 'store_date' => today()->toDateString(),
            'image' => ['original_url' => 'https://example.test/500A.jpg'],
        ]]]),
    ]);

    expect(app(RefreshTitle::class)->execute($series, 'en'))->toBe(1);
    $entries = $reading();
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->progress)->toBe(1)
        ->and($entries[0]->media->progressTotal)->toBe(2)
        ->and($entries[0]->nextPart->ref)->toBe('42:201')
        ->and($entries[0]->nextPart->posterPath)->toBe('https://example.test/500A.jpg')
        ->and($reader->notifications()->sole()->data['event'])->toBe('issue_released')
        ->and(app(TodaysReleases::class)->announce($reader, today()->toDateString()))->toBe(0)
        ->and(app(RefreshTitle::class)->execute($series, 'en'))->toBe(0)
        ->and(LibraryEntry::query()->ofRoots()->sole()->next_episode_id)
        ->toBe($series->children()->where('provider_ref', '42:201')->sole()->id);
    Http::assertSentCount(2);
    Queue::assertNotPushed(EnrichShowSchedule::class);
});

test('issue dates reach the calendar without activating the broadcast schedule, show toggles or episode alerts', function () {
    $user = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['status' => TitleStatus::Publishing]);
    $issue = MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $series->id, 'number' => 1,
        'release_date' => today()->addWeek(), 'metadata' => ['issueNumber' => '1'],
    ]);
    $type = app(MediaTypeRegistry::class)->get($series->type);
    $issueType = app(MediaTypeRegistry::class)->get($issue->type);
    $changes = app(MetadataChanges::class);
    $feed = app(ReleaseFeed::class);
    $before = $changes->snapshot($series);
    expect($changes->typeOptions($type))->toBe([])
        ->and($before->seasons)->toBe([])
        ->and($before->episodes)->toBeNull()
        ->and($feed->sourcesOf($type))->toHaveCount(1)
        ->and($feed->sourcesOf($type)[0])->toBeInstanceOf(IssueReleases::class)
        ->and($feed->sourcesOf($issueType))->toBe([])
        ->and(app(UpcomingTitleWindow::class)->admitsStored($issue))->toBeFalse()
        ->and(app(RefreshRoots::class)->activeIds()->all())->not->toContain($series->id);

    $series->update(['status' => TitleStatus::Finished]);
    $issue->update(['release_date' => today()->addWeeks(2)]);
    Follow::factory()->for($user)->for($series, 'mediaItem')->create(['mode' => FollowMode::Follow]);
    expect($changes->diff($series, $before))->toBe([])
        ->and($feed->entries($user, Surface::Calendar, today()->toDateString(), today()->addMonth()->toDateString())->sole()->itemId)->toBe($issue->id)
        ->and(app(RefreshRoots::class)->activeIds()->all())->toContain($series->id);
    Http::assertNothingSent();
});

test('a series bell tracks its reader through an older drop, a completion and a new cycle', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 1]]);
    $issue = MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $series->id, 'number' => 1,
        'release_date' => today(), 'provider_ref' => $series->provider_ref.':100', 'source_id' => '100', 'metadata' => ['issueNumber' => '0'],
    ]);
    $audience = fn () => app(TrackedAudience::class)->usersFor($series)->pluck('id')->all();
    $tracking = fn () => app(TrackedTitles::class)->of($reader, Surface::Notifications);
    Play::factory()->for($reader)->for($series, 'mediaItem')->dropped()->onDay('2025-01-01')->create(['amount' => 1]);
    Play::factory()->for($reader)->for($series, 'mediaItem')->onDay('2025-02-01')->create(['amount' => 1]);
    projectLibrary($reader);
    expect($tracking())->toBe([$series->id => TrackingSource::Activity])
        ->and($audience())->toBe([$reader->id]);

    app(SetFollow::class)->execute($reader, $series, FollowMode::Mute);
    expect($tracking())->toBe([])->and($audience())->toBe([]);
    app(SetFollow::class)->execute($reader, $series, FollowMode::Follow);
    expect($tracking())->toBe([$series->id => TrackingSource::ManualFollow])
        ->and(app(TodaysReleases::class)->announce($reader, today()->toDateString()))->toBe(0)
        ->and(app(ReleaseFeed::class)->entries($reader, Surface::Calendar, today()->toDateString(), today()->toDateString())->sole()->itemId)->toBe($issue->id)
        ->and($reader->notifications()->exists())->toBeFalse();
    app(SetFollow::class)->execute($reader, $series, null);
    app(StartRewatch::class)->execute($reader, $series);
    app(DropAttempt::class)->execute($reader, $series, WatchedAt::now());
    expect($tracking())->toBe([])->and($audience())->toBe([]);
    app(MarkWatched::class)->execute($reader, $issue, WatchedAt::now());
    expect($tracking())->toBe([$series->id => TrackingSource::Activity])
        ->and($audience())->toBe([$reader->id])
        ->and($reader->notifications()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('undated reads only track their owner while the series has a remaining trace', function () {
    $reader = User::factory()->create();
    $other = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 1]]);
    $issue = MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $series->id, 'number' => 1,
        'provider_ref' => $series->provider_ref.':100', 'metadata' => ['issueNumber' => '0'],
    ]);
    $audience = fn () => app(TrackedAudience::class)->usersFor($series)->pluck('id')->all();
    $tracking = fn (User $user) => app(TrackedTitles::class)->of($user, Surface::Notifications);
    app(BackfillIssueReads::class)->execute($reader, $series, new IssueReadMapping([$issue]));
    expect($tracking($reader))->toBe([$series->id => TrackingSource::Activity])
        ->and($tracking($other))->toBe([])
        ->and($audience())->toBe([$reader->id]);
    app(UnmarkWatched::class)->execute($reader, $issue);
    expect($tracking($reader))->toBe([])
        ->and($audience())->toBe([])
        ->and($reader->notifications()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('a drop retained as history does not mute a later reading, but a new backdated drop does', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create();
    Play::factory()->for($reader)->for($series, 'mediaItem')->dropped()->onDay('2024-01-02')
        ->create(['amount' => 1, 'issues_mapped' => true, 'prior_attempt' => true]);
    projectLibrary($reader);

    $audience = fn () => app(TrackedAudience::class)->usersFor($series)->pluck('id')->all();
    expect($audience())->toBe([$reader->id]);
    Play::factory()->for($reader)->for($series, 'mediaItem')->onDay('2025-04-02')
        ->create(['issues_mapped' => true, 'amount' => 3]);
    Play::factory()->for($reader)->for($series, 'mediaItem')->dropped()->onDay('2025-03-01')->create();
    projectLibrary($reader);
    expect($audience())->toBe([]);
    Http::assertNothingSent();
});

test('skipping one issue keeps the series active while a series hold or drop pauses its alerts', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create();
    $issue = MediaItem::factory()->comic()->create([
        'type' => 'issue', 'parent_id' => $series->id, 'number' => 1,
        'provider_ref' => $series->provider_ref.':100', 'metadata' => ['issueNumber' => '0'],
    ]);
    $audience = fn () => app(TrackedAudience::class)->usersFor($series)->pluck('id')->all();
    $tracking = fn () => app(TrackedTitles::class)->of($reader, Surface::Notifications);
    app(DropAttempt::class)->execute($reader, $issue, WatchedAt::now());
    expect($tracking())->toBe([$series->id => TrackingSource::Activity])
        ->and($audience())->toBe([$reader->id]);

    app(SetMediaStatus::class)->execute($reader, $series, MediaUserStatus::OnHold);
    expect($tracking())->toBe([])
        ->and($audience())->toBe([])
        ->and(app(RefreshRoots::class)->activeIds()->all())->not->toContain($series->id);
    app(DropAttempt::class)->execute($reader, $series, WatchedAt::now());
    expect($tracking())->toBe([])
        ->and($audience())->toBe([]);
    app(UndoDrop::class)->execute($reader, $series);
    expect($tracking())->toBe([$series->id => TrackingSource::Activity])
        ->and($audience())->toBe([$reader->id]);
    Http::assertNothingSent();
});
