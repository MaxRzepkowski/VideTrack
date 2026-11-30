<?php

use App\Enums\TaskRunStatus;
use App\Integrations\Import\ImportSourceRegistry;
use App\Integrations\MdbList\MdbListSource;
use App\Jobs\RefreshCollections;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\AbandonedRuns;
use App\Tasks\QueuedJobs;
use App\Tasks\TaskName;

beforeEach(fn () => config(['queue.default' => 'database']));

/** A run of the weekly collections refresh, its job queued as the scheduler queues it. */
function queuedCollectionsRun(): TaskRun
{
    RefreshCollections::queueTask();

    return TaskRun::query()->latest('id')->firstOrFail();
}

/** The queue emptied under its runs, the way `queue:clear` leaves it. */
function clearTheQueue(): void
{
    QueuedJobs::query()?->delete();
}

function pastTheGrace(): void
{
    test()->travel(AbandonedRuns::GRACE_SECONDS + 1)->seconds();
}

function runsOfCollections(): int
{
    return TaskRun::query()->where('name', TaskName::RefreshCollections->value)->count();
}

test("a job's queue entry names the run it carries, and any other job's names none", function () {
    $run = queuedCollectionsRun();
    dispatch(fn () => null);

    $carried = QueuedJobs::query()?->orderBy('id')->pluck('payload')->map(fn (string $payload): mixed => json_decode($payload, true)[AbandonedRuns::PAYLOAD_KEY]);

    expect($carried?->all())->toBe([$run->id, null]);
});

test('a run whose job left the queue is closed as cut off and its task queued again', function () {
    $run = queuedCollectionsRun();
    clearTheQueue();
    pastTheGrace();

    expect(app(AbandonedRuns::class)->recover())->toBe(1)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and($run->summary)->toBe(__('tasks.run_abandoned'))
        ->and(runsOfCollections())->toBe(2)
        ->and(TaskRun::query()->inFlight(TaskName::RefreshCollections)->count())->toBe(1)
        ->and(QueuedJobs::query()?->count())->toBe(1);
});

test('a task whose runs keep being abandoned is queued again once a day at most', function () {
    queuedCollectionsRun();
    clearTheQueue();
    pastTheGrace();
    app(AbandonedRuns::class)->recover();

    clearTheQueue();
    pastTheGrace();
    app(AbandonedRuns::class)->recover();

    expect(runsOfCollections())->toBe(2)
        ->and(TaskRun::query()->inFlight(TaskName::RefreshCollections)->exists())->toBeFalse();

    // A day on, the scheduler's next run is abandoned too.
    $this->travel(AbandonedRuns::QUEUE_AGAIN_EVERY_SECONDS)->seconds();
    queuedCollectionsRun();
    clearTheQueue();
    pastTheGrace();
    app(AbandonedRuns::class)->recover();

    expect(runsOfCollections())->toBe(4)
        ->and(TaskRun::query()->inFlight(TaskName::RefreshCollections)->count())->toBe(1);
});

test('a task the scheduler went on running since its run was abandoned is not queued again', function () {
    $stuck = queuedCollectionsRun();
    clearTheQueue();
    $this->travel(1)->weeks();
    $since = queuedCollectionsRun();
    $since->markStarted();
    $since->markSuccess('Refreshed.');

    expect(app(AbandonedRuns::class)->recover())->toBe(1)
        ->and($stuck->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and(runsOfCollections())->toBe(2);
});

test('a run whose job waits or is at work stays open, however long it takes', function () {
    $waiting = queuedCollectionsRun();
    $atWork = TaskRun::queueTask(TaskName::RefreshEvents->value);
    dispatch(new RefreshCollections($atWork));
    $atWork->markStarted();
    QueuedJobs::query()?->where('id', QueuedJobs::query()->max('id'))->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);

    $this->travel(1)->days();

    expect(app(AbandonedRuns::class)->recover())->toBe(0)
        ->and($waiting->refresh()->status)->toBe(TaskRunStatus::Pending)
        ->and($atWork->refresh()->status)->toBe(TaskRunStatus::Started);
});

test('a run written a moment ago may still be waiting for its job', function () {
    $run = TaskRun::queueTask(TaskName::RefreshCollections->value);

    $this->travel(AbandonedRuns::GRACE_SECONDS - 1)->seconds();

    expect(app(AbandonedRuns::class)->recover())->toBe(0)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Pending);
});

test("a user's run is closed but not queued again: what it was to read may be gone", function () {
    $run = TaskRun::queueTask(ImportSourceRegistry::taskName(MdbListSource::CODE), User::factory()->create()->id);
    pastTheGrace();

    app(AbandonedRuns::class)->recover();

    expect($run->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and(TaskRun::query()->count())->toBe(1);
});

test('a queue entry that names no run may be any run, so nothing is closed while it waits', function () {
    $run = TaskRun::queueTask(TaskName::RefreshCollections->value);
    QueuedJobs::query()?->insert(['queue' => 'default', 'payload' => '{"displayName":"App\\\\Jobs\\\\RefreshCollections"}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
    pastTheGrace();

    expect(app(AbandonedRuns::class)->recover())->toBe(0)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Pending);
});

test('a queue that keeps its jobs elsewhere cannot tell, and closes nothing', function () {
    config(['queue.default' => 'sync']);
    $run = TaskRun::queueTask(TaskName::RefreshCollections->value);
    pastTheGrace();

    expect(app(AbandonedRuns::class)->recover())->toBe(0)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Pending);
});

test('the catch-up closes abandoned runs before it looks for missed windows', function () {
    $run = queuedCollectionsRun();
    clearTheQueue();
    pastTheGrace();

    $this->artisan('tasks:catch-up')
        ->expectsOutput('Closed 1 task runs whose job left the queue.')
        ->assertSuccessful();

    expect($run->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and(TaskRun::query()->inFlight(TaskName::RefreshCollections)->count())->toBe(1);
});
