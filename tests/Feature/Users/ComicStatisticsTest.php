<?php

use App\Actions\Library\CaptureIssueReads;
use App\Actions\Media\BuildWatchStats;
use App\Actions\Users\BuildStatisticsPage;
use App\Enums\MediaUserStatus;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use App\Users\Statistics\StatisticsPeriod;
use App\Users\Statistics\UserHistory;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    enableComicsModule();
});

function statisticsIssue(MediaItem $comic, int $number, ?string $printed = null): MediaItem
{
    $sourceId = (string) ($comic->id * 1000 + $number);

    return MediaItem::factory()->comic()->create([
        'type' => 'issue',
        'parent_id' => $comic->id,
        'provider_ref' => $comic->provider_ref.':'.$sourceId,
        'source_id' => $sourceId,
        'number' => $number,
        'release_date' => '2020-01-01',
        'metadata' => ['issueNumber' => $printed ?? (string) ($number - 1)],
    ]);
}

test('every issue reading costs one issue across cycles while skips and series statuses cost nothing', function () {
    $user = User::factory()->create(['preferences' => ['reading_pace_issues' => 4]]);
    $series = MediaItem::factory()->comic()->create();
    $first = statisticsIssue($series, 1);
    $second = statisticsIssue($series, 2);
    $cycle = WatchCycle::factory()->for($user)->for($series, 'mediaItem')->create();

    Play::factory()->for($user)->for($first, 'mediaItem')->count(2)->create();
    Play::factory()->for($user)->for($first, 'mediaItem')->create(['watch_cycle_id' => $cycle->id]);
    Play::factory()->for($user)->for($second, 'mediaItem')->dropped()->create();
    Play::factory()->for($user)->for($series, 'mediaItem')->dropped()->create(['watch_cycle_id' => $cycle->id]);
    Play::factory()->for($second, 'mediaItem')->create();
    projectEveryLibrary();

    $dashboard = app(BuildWatchStats::class)->execute($user);
    $scope = app(UserHistory::class)->scope($user, StatisticsPeriod::whole(), 'comic');
    $page = app(BuildStatisticsPage::class)->execute($user, $scope);

    expect($dashboard)->not->toHaveKey('issue')
        ->and((array) $dashboard['comic'])->toBe(['amount' => 3, 'watched' => 1, 'plays' => 3, 'titles' => 1, 'estimatedMinutes' => 45])
        ->and($page->tiles['comic'])->toEqual($dashboard['comic'])
        ->and($page->summary->readingMinutes)->toBe(45)
        ->and($scope->completions)->toHaveCount(3);
});

test('a series on hold with no counter creates no extra issue or attempt', function () {
    $user = User::factory()->create();
    $series = MediaItem::factory()->comic()->create();
    $issue = statisticsIssue($series, 1);
    Play::factory()->for($user)->for($issue, 'mediaItem')->create();
    MediaUserState::factory()->for($user)->for($series, 'mediaItem')->create(['status' => MediaUserStatus::OnHold, 'progress' => null]);
    projectLibrary($user);

    $tile = app(BuildWatchStats::class)->execute($user)['comic'];
    expect($tile->amount)->toBe(1)
        ->and($tile->watched)->toBe(1)
        ->and($tile->plays)->toBe(1)
        ->and($tile->titles)->toBe(1);
});

test('a backdated drop still closes a series with a later issue date', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 2]]);
    $first = statisticsIssue($series, 1);
    statisticsIssue($series, 2);
    Play::factory()->for($reader)->for($first, 'mediaItem')->onDay('2025-01-02')->create();
    Play::factory()->for($reader)->for($series, 'mediaItem')->dropped()->onDay('2025-01-01')->create();
    projectLibrary($reader);

    $scope = app(UserHistory::class)->scope($reader, StatisticsPeriod::whole(), 'comic');
    $page = app(BuildStatisticsPage::class)->execute($reader, $scope);
    expect($page->titles->dropped->total)->toBe(1)
        ->and($page->titles->inProgress->total)->toBe(0);
});

test('completed and dropped marks agree before and after the issue list is loaded', function () {
    $reader = User::factory()->create();
    [$finished, $dropped] = MediaItem::factory()->comic()->count(2)->create(['metadata' => ['issues' => 4]]);
    Play::factory()->for($reader)->for($finished, 'mediaItem')->onDay('2025-01-01')->create(['amount' => 4]);
    Play::factory()->for($reader)->for($dropped, 'mediaItem')->dropped()->onDay('2025-01-02')->create(['amount' => 2]);
    projectLibrary($reader);

    $statistics = fn () => app(BuildStatisticsPage::class)->execute(
        $reader, app(UserHistory::class)->scope($reader, StatisticsPeriod::whole(), 'comic'),
    );
    $before = $statistics();
    foreach ([$finished, $dropped] as $series) {
        foreach (range(1, 4) as $number) {
            statisticsIssue($series, $number);
        }
        app(CaptureIssueReads::class)->execute($reader, $series);
    }
    projectLibrary($reader);
    $after = $statistics();

    expect($before->titles->completed->total)->toBe(1)
        ->and($before->titles->dropped->total)->toBe(1)
        ->and($before->titles->inProgress->total)->toBe(0)
        ->and($before->tiles['comic']->amount)->toBe(6)
        ->and($after->titles)->toEqual($before->titles)
        ->and($after->tiles['comic'])->toEqual($before->tiles['comic']);
});

test('a later issue puts a series back in progress without rewriting the period of a prior drop', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 2]]);
    $first = statisticsIssue($series, 1);
    statisticsIssue($series, 2);
    Play::factory()->for($reader)->for($series, 'mediaItem')->dropped()->onDay('2024-01-02')
        ->create(['amount' => 1, 'issues_mapped' => true, 'prior_attempt' => true]);
    Play::factory()->for($reader)->for($first, 'mediaItem')->onDay('2025-01-02')->create();
    projectLibrary($reader);

    $page = fn (StatisticsPeriod $period) => app(BuildStatisticsPage::class)->execute(
        $reader, app(UserHistory::class)->scope($reader, $period, 'comic'),
    );
    $current = $page(StatisticsPeriod::whole());
    expect($page(StatisticsPeriod::ofYear(2024))->titles->dropped->total)->toBe(1)
        ->and($current->titles->dropped->total)->toBe(0)
        ->and($current->titles->inProgress->total)->toBe(1)
        ->and($current->tiles['comic']->amount)->toBe(2);
});

test('history day headings use issue counts for readings and omit days consisting solely of skips', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $series = MediaItem::factory()->comic()->create();
    $read = statisticsIssue($series, 1);
    $skipped = statisticsIssue($series, 2);
    Play::factory()->for($user)->for($read, 'mediaItem')->count(2)->onDay('2025-02-01')->create();
    Play::factory()->for($user)->for($skipped, 'mediaItem')->dropped()->onDay('2025-02-02')->create();
    projectLibrary($user);

    $this->actingAs($user)
        ->get(route('users.history', ['user' => $user->username]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('dayTotals.2025-02-01', ['issues' => 2])
            ->missing('dayTotals.2025-02-02'));
});

test('a reading marathon shows the printed issue numbers in series order and counts rereads only towards time', function () {
    $user = User::factory()->create(['preferences' => ['reading_pace_issues' => 7]]);
    $series = MediaItem::factory()->comic()->create();
    $last = statisticsIssue($series, 3, '500A');
    $first = statisticsIssue($series, 1, '0');
    $middle = statisticsIssue($series, 2, '9');

    foreach ([$last, $first, $middle, $middle] as $issue) {
        Play::factory()->for($user)->for($issue, 'mediaItem')->onDay('2025-03-01')->create();
    }
    projectLibrary($user);

    $this->actingAs($user)
        ->get(route('statistics', ['period' => 2025, 'type' => 'comic']))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('records.marathon.parts', 3)
                ->where('records.marathon.first', ['season' => null, 'number' => '0'])
                ->where('records.marathon.last', ['season' => null, 'number' => '500A'])
                ->where('records.marathon.minutes', 34)));
});

test('an imported issue counts under its series before and after projection', function () {
    $user = User::factory()->create();
    $series = MediaItem::factory()->comic()->create();
    $issue = statisticsIssue($series, 1);
    Play::factory()->for($user)->for($issue, 'mediaItem')->create();

    $tile = app(BuildWatchStats::class)->execute($user)['comic'];
    projectLibrary($user);

    expect($tile->amount)->toBe(1)
        ->and($tile->watched)->toBe(1)
        ->and($tile->titles)->toBe(1)
        ->and(app(BuildWatchStats::class)->execute($user)['comic'])->toEqual($tile);
});

test('undated issues count on the dashboard without inventing a day or doubling a reread in the distinct count', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $series = MediaItem::factory()->comic()->create();
    $first = statisticsIssue($series, 1);
    $second = statisticsIssue($series, 2);
    DB::table('undated_issue_reads')->insert([
        ['user_id' => $user->id, 'media_item_id' => $first->id],
        ['user_id' => $user->id, 'media_item_id' => $second->id],
        ['user_id' => $other->id, 'media_item_id' => $second->id],
    ]);
    Play::factory()->for($user)->for($first, 'mediaItem')->create();
    projectEveryLibrary();

    $tile = app(BuildWatchStats::class)->execute($user)['comic'];
    $scope = app(UserHistory::class)->scope($user, StatisticsPeriod::whole(), 'comic');
    $page = app(BuildStatisticsPage::class)->execute($user, $scope);

    expect($tile->amount)->toBe(3)
        ->and($tile->watched)->toBe(2)
        ->and($tile->plays)->toBe(1)
        ->and($tile->titles)->toBe(1)
        ->and($scope->shown)->toHaveCount(1)
        ->and($page->tiles['comic']->amount)->toBe(1)
        ->and(app(BuildWatchStats::class)->execute($other)['comic']->amount)->toBe(1);
});

test('mapping an open issue counter preserves its amount and creates no history entries', function () {
    $user = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 3]]);
    statisticsIssue($series, 1);
    statisticsIssue($series, 2);
    statisticsIssue($series, 3);
    MediaUserState::factory()->for($user)->for($series, 'mediaItem')->create(['status' => MediaUserStatus::OnHold, 'progress' => 2]);

    $before = app(BuildWatchStats::class)->execute($user)['comic'];
    app(CaptureIssueReads::class)->execute($user, $series);
    projectLibrary($user);
    $after = app(BuildWatchStats::class)->execute($user)['comic'];

    expect($before->amount)->toBe(2)
        ->and($after->amount)->toBe(2)
        ->and($after->watched)->toBe(2)
        ->and($after->plays)->toBe(0)
        ->and($after->titles)->toBe(1)
        ->and(app(UserHistory::class)->of($user))->toBeEmpty();
});

test('only an open counter for the same reader and series yields to individually mapped reads', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    [$mapped, $startedAgain, $untouched] = MediaItem::factory()->comic()->count(3)->create(['metadata' => ['issues' => 4]]);
    $number = statisticsIssue($mapped, 1);
    $previous = statisticsIssue($startedAgain, 1);
    $closed = Play::factory()->for($user)->for($startedAgain, 'mediaItem')->create(['amount' => 1, 'issues_mapped' => true]);
    DB::table('undated_issue_reads')->insert([
        ['user_id' => $user->id, 'media_item_id' => $number->id, 'play_id' => null],
        ['user_id' => $user->id, 'media_item_id' => $previous->id, 'play_id' => $closed->id],
    ]);

    foreach ([$mapped, $startedAgain, $untouched] as $series) {
        MediaUserState::factory()->for($user)->for($series, 'mediaItem')->create(['status' => MediaUserStatus::OnHold, 'progress' => 2]);
    }
    MediaUserState::factory()->for($other)->for($mapped, 'mediaItem')->create(['progress' => 3]);
    projectEveryLibrary();

    $stats = app(BuildWatchStats::class);
    $tile = $stats->execute($user)['comic'];
    expect($tile->amount)->toBe(1 + 1 + 2 + 2)
        ->and($tile->titles)->toBe(3)
        ->and($tile->plays)->toBe(1)
        ->and($stats->execute($other)['comic']->amount)->toBe(3);
});

test('resuming a dropped series keeps mapped readings when the drop is cleared', function () {
    $user = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 2]]);
    statisticsIssue($series, 1);
    statisticsIssue($series, 2);
    $drop = Play::factory()->for($user)->for($series, 'mediaItem')->dropped()->create(['amount' => 2]);
    app(CaptureIssueReads::class)->execute($user, $series);
    projectLibrary($user);
    $before = app(BuildWatchStats::class)->execute($user)['comic'];

    $drop->delete();
    projectLibrary($user);
    $after = app(BuildWatchStats::class)->execute($user)['comic'];

    expect($before->amount)->toBe(2)
        ->and($before->plays)->toBe(1)
        ->and($after->amount)->toBe(2)
        ->and($after->watched)->toBe(2)
        ->and($after->plays)->toBe(0)
        ->and($after->titles)->toBe(1);
});

test('a series completion freezes its issue count at mapping and shares the title with dated issues', function () {
    $user = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 2]]);
    $issue = statisticsIssue($series, 1);
    statisticsIssue($series, 2);
    Play::factory()->for($user)->for($series, 'mediaItem')->dropped()->onDay('2024-01-01')->create(['amount' => 1]);
    Play::factory()->for($user)->for($series, 'mediaItem')->onDay('2025-01-01')->create(['amount' => null]);
    app(CaptureIssueReads::class)->execute($user, $series);
    statisticsIssue($series, 3);
    app(CaptureIssueReads::class)->execute($user, $series);
    Play::factory()->for($user)->for($issue, 'mediaItem')->onDay('2025-02-01')->create();
    projectLibrary($user);

    $tile = app(BuildWatchStats::class)->execute($user)['comic'];
    $scope = app(UserHistory::class)->scope($user, StatisticsPeriod::whole(), 'comic');
    $page = app(BuildStatisticsPage::class)->execute($user, $scope);

    expect($tile->amount)->toBe(4)
        ->and($tile->plays)->toBe(3)
        ->and($tile->titles)->toBe(1)
        ->and($scope->completions)->toHaveCount(2)
        ->and($page->titles->completed->total)->toBe(0)
        ->and($page->titles->inProgress->total)->toBe(1)
        ->and($page->tiles['comic'])->toEqual($tile);
});
