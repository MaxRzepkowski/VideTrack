<?php

namespace App\Tasks;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The queue's jobs where the instance can read them: a database queue keeps
 * them in a table on its own connection; any other queue keeps them
 * elsewhere, and there is nothing to read.
 */
final class QueuedJobs
{
    /** The table the queue keeps its jobs in; none for a queue that keeps them elsewhere. */
    public static function table(): ?string
    {
        $queue = config()->string('queue.default');

        return config("queue.connections.{$queue}.driver") === 'database' ? config()->string("queue.connections.{$queue}.table") : null;
    }

    public static function query(): ?Builder
    {
        $table = self::table();

        if ($table === null) {
            return null;
        }

        $connection = config('queue.connections.'.config()->string('queue.default').'.connection');

        return DB::connection(is_string($connection) ? $connection : null)->table($table);
    }

    /** How long a job taken by a worker stays its own before the queue hands it to another. */
    public static function retryAfterSeconds(): int
    {
        return config()->integer('queue.connections.'.config()->string('queue.default').'.retry_after');
    }
}
