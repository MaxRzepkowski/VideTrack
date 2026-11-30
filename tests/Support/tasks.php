<?php

use App\Jobs\Middleware\OneRunAtATime;
use App\Models\TaskRun;
use App\Tasks\ScheduledTasks;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;

// Scheduled tasks run the way the scheduler runs them (the queue is sync).

function runScheduledTask(string $name): TaskRun
{
    collect(ScheduledTasks::all())->firstWhere('name', $name)->queue->__invoke();

    return TaskRun::query()->where('name', $name)->latest('id')->firstOrFail();
}

/**
 * One pass of the worker over the database queue, the way the queue container
 * runs it (its --tries=3 is the default a job without a budget of its own
 * gets).
 */
function workOnce(): void
{
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 3));
}

/** The lock a run of this task holds while it works. */
function holdTaskLock(object $job, TaskRun $run): void
{
    Cache::lock(OneRunAtATime::lockName(OneRunAtATime::keyOf($run)), $job->timeout)->get();
}
