<?php

namespace App\Console\Commands;

use App\Enums\TaskRunStatus;
use App\Jobs\Middleware\OneRunAtATime;
use App\Models\TaskRun;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\MaintenanceRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hands back the work a worker held when the container stopped under it. A
 * job it had taken stays reserved in a database queue until the retry window
 * passes, about an hour, and the lock of the run or check it was working on
 * until the job's timeout: the work would come back only then. Run where no
 * worker can be at work, as the container's start does before it starts the
 * worker.
 */
class QueueRecoverCommand extends Command
{
    protected $signature = 'vide:queue:recover';

    protected $description = 'Release the jobs and task locks a stopped worker held (only while no worker runs)';

    public function handle(MaintenanceRegistry $checks): int
    {
        // The tries a job spent stay spent: one that keeps dying with its worker still runs out of them.
        $released = $this->releaseReservedJobs();

        // Locks live in the cache whatever the queue: a job another queue hands back would wait behind them too.
        $runs = TaskRun::query()->where('status', TaskRunStatus::Started)->get(['name', 'user_id']);

        foreach ($runs as $run) {
            Cache::lock(OneRunAtATime::lockName(OneRunAtATime::keyOf($run)))->forceRelease();
        }

        foreach ($checks->codes() as $code) {
            Cache::lock(MaintenanceChecks::lockName($code))->forceRelease();
        }

        $this->info($released === null
            ? 'Released the task locks a stopped worker held; this queue hands back its jobs itself.'
            : "Released {$released} jobs and the task locks a stopped worker held.");

        return self::SUCCESS;
    }

    /** How many jobs went back to a database queue; none for a queue that hands them back itself. */
    private function releaseReservedJobs(): ?int
    {
        $queue = config()->string('queue.default');

        if (config("queue.connections.{$queue}.driver") !== 'database') {
            return null;
        }

        $connection = config("queue.connections.{$queue}.connection");

        return DB::connection(is_string($connection) ? $connection : null)
            ->table(config()->string("queue.connections.{$queue}.table"))
            ->whereNotNull('reserved_at')
            ->update(['reserved_at' => null]);
    }
}
