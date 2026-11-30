<?php

use App\Enums\TaskRunStatus;
use App\Jobs\Middleware\OneRunAtATime;
use App\Jobs\RefreshCollections;
use App\Jobs\RunMaintenanceChecks;
use App\Models\TaskRun;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\MaintenanceRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** A run the worker had taken and started when the container was stopped under it. */
function runCutShort(): TaskRun
{
    config(['queue.default' => 'database']);
    $run = TaskRun::queueTask('refresh-collections');
    $job = new RefreshCollections($run);
    dispatch($job);
    $run->markStarted();
    holdTaskLock($job, $run);
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);

    return $run;
}

test('a run cut short by a stop runs again at the next start, not an hour later', function () {
    $run = runCutShort();

    $this->artisan('vide:queue:recover')
        ->expectsOutput('Released 1 jobs and the task locks a stopped worker held.')
        ->assertSuccessful();
    workOnce();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Success);
});

test('without it the run waits behind the job and the lock its stopped worker left', function () {
    $run = runCutShort();

    workOnce();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Started);
});

test('a job keeps the tries it spent', function () {
    runCutShort();

    $this->artisan('vide:queue:recover');

    expect(DB::table('jobs')->value('attempts'))->toBe(1)
        ->and(DB::table('jobs')->value('reserved_at'))->toBeNull();
});

test('under a queue that hands back jobs itself, the locks are released all the same', function () {
    $run = runCutShort();
    config(['queue.default' => 'sync']);

    $this->artisan('vide:queue:recover')
        ->expectsOutput('Released the task locks a stopped worker held; this queue hands back its jobs itself.')
        ->assertSuccessful();

    expect(Cache::lock(OneRunAtATime::lockName(OneRunAtATime::keyOf($run)), 60)->get())->toBeTrue()
        ->and(DB::table('jobs')->value('reserved_at'))->not->toBeNull();
});

test('a maintenance check cut short is not taken for one still at work', function () {
    $code = app(MaintenanceRegistry::class)->codes()[0];
    Cache::lock(MaintenanceChecks::lockName($code), RunMaintenanceChecks::TIMEOUT_SECONDS)->get();

    $this->artisan('vide:queue:recover');

    expect(Cache::lock(MaintenanceChecks::lockName($code), 60)->get())->toBeTrue();
});
