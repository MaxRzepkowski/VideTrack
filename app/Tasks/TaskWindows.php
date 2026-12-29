<?php

namespace App\Tasks;

use App\Enums\TaskRunStatus;
use App\Models\TaskRun;
use App\Support\Numbers;
use App\Support\QueryRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/** The queue reserves a window. Only a run that reported its end survives pruning. */
final class TaskWindows
{
    /**
     * The scheduler and catch-up can meet in the same minute. Read the
     * reservations and enqueue under the same immediate SQLite transaction.
     *
     * @param  list<ScheduledTask>  $tasks
     * @return array<string, Carbon> queued tasks and their due times
     */
    public static function queueDue(array $tasks, Carbon $now): array
    {
        return DB::transaction(function () use ($tasks, $now): array {
            $runs = TaskRun::query()->whereNull('user_id')
                ->whereNot(['status' => TaskRunStatus::Failure, 'finished_at' => null])
                ->selectRaw('name, max(queued_at) as queued_at')->groupBy('name')
                ->toBase()->unionAll(DB::table('task_windows')->select('name', 'queued_at'));
            $latest = DB::query()->fromSub($runs, 'windows')
                ->selectRaw('name, max(queued_at) as last_queued_at')->groupBy('name')->get()
                ->mapWithKeys(fn (stdClass $row): array => [QueryRow::text($row, 'name') => QueryRow::moment($row, 'last_queued_at')]);

            $queued = [];
            foreach ($tasks as $task) {
                $due = $task->previousRunAt($now);
                if ($latest->get($task->name->value)?->gte($due) === true) {
                    continue;
                }

                ($task->queue)();
                $queued[$task->name->value] = $due;
            }

            return $queued;
        });
    }

    /** @param  Builder<TaskRun>  $runs */
    public static function prune(Builder $runs): int
    {
        return DB::transaction(function () use ($runs): int {
            // A restore leaves interrupted failures without an end. They
            // must never hide an earlier completed window or reserve a new one.
            $finished = (clone $runs)->whereNull('user_id')->whereNotNull('finished_at')
                ->selectRaw('name, max(queued_at)')->groupBy('name')->toBase();
            DB::statement('insert into task_windows (name, queued_at) '.$finished->toSql()
                .' on conflict(name) do update set queued_at = max(task_windows.queued_at, excluded.queued_at)', $finished->getBindings());

            return Numbers::intOrFail($runs->delete());
        });
    }
}
