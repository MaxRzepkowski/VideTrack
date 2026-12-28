<?php

use App\Actions\Library\SyncListMembership;
use App\Enums\TaskRunStatus;
use App\Jobs\NotifyTodaysReleases;
use App\Jobs\SendChannelDigests;
use App\Models\MediaItem;
use App\Models\NotificationChannel;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\Backups\AfterRestore;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\TaskName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setTime(5, 30));
});

test('a restore queues a fresh run for the interrupted release window once', function (bool $started) {
    config(['queue.default' => 'database']);
    NotifyTodaysReleases::queueTask();
    $run = TaskRun::query()->sole();
    if ($started) {
        $run->markStarted();
    }
    $import = TaskRun::queueTask('import', User::factory()->create()->id);

    $this->travel(1)->hour();
    app(AfterRestore::class)->settle(DB::getDefaultConnection(), null);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and($run->finished_at)->toBeNull()
        ->and($run->summary)->toBe(__('tasks.run_cut_off_by_restore'))
        ->and($import->refresh()->status)->toBe(TaskRunStatus::Failure);

    $this->artisan('tasks:catch-up')->assertSuccessful();
    $this->artisan('tasks:catch-up')->assertSuccessful();

    expect(TaskRun::query()->inFlight(TaskName::NotifyReleases)->sole()->queued_at->equalTo(now()))->toBeTrue()
        ->and(DB::table('jobs')->where('payload->displayName', NotifyTodaysReleases::class)->count())->toBe(1)
        ->and(TaskRun::query()->where('name', 'import')->count())->toBe(1);
})->with(['queued' => false, 'started' => true]);

test('a release run that ended before the backup keeps its window', function (bool $success) {
    config(['queue.default' => 'database']);
    $run = TaskRun::queueTask(TaskName::NotifyReleases->value);
    $success ? $run->markSuccess('Done') : $run->markFailure('Failed');
    $this->travel(1)->hour();
    TaskRun::queueTask(TaskName::NotifyReleases->value);

    app(AfterRestore::class)->settle(DB::getDefaultConnection(), null);
    $this->artisan('tasks:catch-up')->assertSuccessful();

    expect($run->refresh()->finished_at)->not->toBeNull()
        ->and(TaskRun::query()->inFlight(TaskName::NotifyReleases)->exists())->toBeFalse()
        ->and(DB::table('jobs')->where('payload->displayName', NotifyTodaysReleases::class)->count())->toBe(0);
})->with([true, false]);

test('the history of an interrupted run expires even though its end is unknown', function () {
    $run = TaskRun::queueTask(TaskName::RefreshCatalog->value);
    app(AfterRestore::class)->settle(DB::getDefaultConnection(), null);
    $this->travel(config()->integer('tracker.retention.task_runs_days') + 1)->days();
    $fresh = TaskRun::queueTask(TaskName::RefreshCatalog->value);
    app(ExpiredDataCleanup::class)->run(new CheckReport);

    expect($run->fresh())->toBeNull()
        ->and($fresh->fresh())->not->toBeNull();
});

test('catching up an interrupted morning honours the delivery history when available', function (bool $lostDisk) {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    migratedScratchDatabase('morning');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('scratch');

    try {
        $user = User::factory()->create();
        discordChannel($user);
        $movie = MediaItem::factory()->movie()->create(['release_date' => today()->toDateString()]);
        app(SyncListMembership::class)->execute($user, $movie, [$user->watchlist()->id]);
        $run = TaskRun::queueTask(TaskName::NotifyReleases->value);
        $backup = scratchDirectory('restored').'/morning.sqlite';
        DB::statement('VACUUM INTO ?', [$backup]);

        app()->call([new NotifyTodaysReleases($run), 'handle']);
        $this->travelTo(now()->setTime(8, 0));
        runChannelDigests();
        Http::assertSentCount(1);
        $sent = $user->notifications()->sole()->id;

        $replaced = DB::connection()->getDatabaseName();
        DB::purge('scratch');
        config(['database.connections.scratch.database' => $backup, 'queue.default' => 'database']);
        $this->travel(15)->minutes();
        app(AfterRestore::class)->settle('scratch', $lostDisk ? null : $replaced);

        $this->artisan('tasks:catch-up')->assertSuccessful();
        DB::table('jobs')->whereNotIn('payload->displayName', [NotifyTodaysReleases::class, SendChannelDigests::class])->update(['queue' => 'other']);
        workOnce();
        $this->travel(1)->second();
        workOnce();

        expect(TaskRun::query()->where('status', TaskRunStatus::Success)->pluck('name')->all())
            ->toEqualCanonicalizing([TaskName::NotifyReleases->value, TaskName::ChannelDigest->value])
            ->and($user->notifications()->sole()->id === $sent)->toBe(! $lostDisk)
            ->and(NotificationChannel::query()->sole()->digest_sent_at->format('H:i'))->toBe($lostDisk ? '08:15' : '08:00');
        Http::assertSentCount($lostDisk ? 2 : 1);
    } finally {
        DB::setDefaultConnection($default);
    }
})->with(['readable database' => false, 'lost disk' => true]);
