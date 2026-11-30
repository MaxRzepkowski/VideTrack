<?php

namespace App\Tasks;

use App\Enums\TaskRunStatus;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Models\TaskRun;
use App\Support\QueryRow;
use Illuminate\Support\Facades\Cache;
use stdClass;

/**
 * Task runs left open with no job to finish them: the job left the queue
 * without its run hearing of it (a cleared queue, a job that never made it in
 * after its run was written, a failure that broke while closing the run). Such
 * a run would hold "Run now" back until the history is pruned. A run counts as
 * abandoned only when no job in the queue carries it, never for taking long:
 * a long run at work still has its job, and closing it would break it.
 */
final readonly class AbandonedRuns
{
    /** The key a job's queue entry names its run under. */
    public const PAYLOAD_KEY = 'taskRun';

    /** A run is written a moment before its job is queued: one this fresh may be waiting for it. */
    public const GRACE_SECONDS = 600;

    /** A scheduled task whose run was abandoned is queued again at most this often, so one that keeps breaking does not loop. */
    public const QUEUE_AGAIN_EVERY_SECONDS = 86400;

    /**
     * What a job's queue entry carries besides the job: the run it does the
     * work of, or null for a job that does none. The key is always there, so
     * an entry without it was queued by a version that did not name its run.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<string, int|null>
     */
    public static function stamp(array $payload): array
    {
        $data = $payload['data'] ?? null;
        $job = is_array($data) ? ($data['command'] ?? null) : null;

        return [self::PAYLOAD_KEY => $job instanceof CarriesTaskRun ? $job->taskRunId() : null];
    }

    /**
     * Closes every abandoned run as interrupted and queues a scheduled task
     * again when the abandoned run was its newest: one the scheduler went on
     * queueing since has nothing to make up for. A user's run (an import) is
     * only closed: what it was to read may be gone. Answers how many runs it
     * closed.
     */
    public function recover(): int
    {
        $jobs = QueuedJobs::query();
        $path = '$.'.self::PAYLOAD_KEY;

        // A queue that keeps its jobs elsewhere cannot tell; an entry that
        // names no run may be any run's, until it is done.
        if ($jobs === null || (clone $jobs)->whereRaw('json_type(payload, ?) is null', [$path])->exists()) {
            return 0;
        }

        // Read where the queue is: it may keep its table on a connection of its own.
        $carried = $jobs->selectRaw('json_extract(payload, ?) as run', [$path])
            ->whereRaw('json_extract(payload, ?) is not null', [$path])
            ->get()
            ->map(fn (stdClass $row): int => QueryRow::int($row, 'run'))
            ->all();

        $abandoned = TaskRun::query()
            ->whereIn('status', TaskRunStatus::open())
            ->where('queued_at', '<=', now()->subSeconds(self::GRACE_SECONDS))
            ->whereNotIn('id', $carried)
            ->get();

        if ($abandoned->isEmpty()) {
            return 0;
        }

        $scheduled = [];

        foreach ($abandoned as $run) {
            if ($run->user_id === null) {
                $scheduled[] = $run->name;
            }
        }

        $newest = TaskRun::query()->latestSystemRunOfEach(array_values(array_unique($scheduled)))->whereKey($abandoned->modelKeys())->get();

        // A run its own failure closed in the meantime keeps the failure's
        // words. A job breaking in the very moment between leaving the queue
        // and closing its run reads as abandoned instead: a window of
        // milliseconds against a pass every half hour.
        $closed = TaskRun::failOpen(TaskRun::query()->whereKey($abandoned->modelKeys()), __('tasks.run_abandoned'));

        foreach ($newest as $run) {
            $this->queueAgain(TaskName::tryFrom($run->name));
        }

        return $closed;
    }

    private function queueAgain(?TaskName $name): void
    {
        $task = $name === null ? null : ScheduledTasks::find($name);
        $key = "abandoned-run:queued-again:{$name?->value}";

        if ($task === null || Cache::has($key)) {
            return;
        }

        if ($task->runNow()) {
            Cache::put($key, true, self::QUEUE_AGAIN_EVERY_SECONDS);
        }
    }
}
