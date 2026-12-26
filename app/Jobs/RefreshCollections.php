<?php

namespace App\Jobs;

use App\Actions\Media\RefreshAllCollections;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use App\Tasks\ProgressReporter;
use App\Tasks\TaskName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Re-syncs every materialized provider collection: title,
 * description and parts — collections grow when new installments release.
 * Reports to `task_runs`.
 */
class RefreshCollections implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    /** A cold sync re-fetches every collection at the provider — well past the 60s default. */
    public int $timeout = 1800;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    public function __construct(private readonly TaskRun $taskRun) {}

    /** Creates the pending task_runs record and queues the job. */
    public static function queueTask(): void
    {
        self::dispatch(TaskRun::queueTask(TaskName::RefreshCollections->value));
    }

    public function handle(RefreshAllCollections $refresh): void
    {
        $this->taskRun->markStarted();

        $result = $refresh->execute(config()->string('tracker.default_locale'), new ProgressReporter($this->taskRun));

        $summary = "Refreshed {$result->refreshed} of {$result->total} collections.";

        if ($result->notified > 0) {
            $summary .= " Sent {$result->notified} new-part notifications.";
        }

        if ($result->removed !== []) {
            $summary .= ' Removed '.count($result->removed).' no longer at the provider.';
        }

        if ($result->skipped !== []) {
            $summary .= ' Skipped '.count($result->skipped).' from a disabled provider.';
        }

        $this->taskRun->markSuccess($summary, $result->errors, [...$result->removed, ...$result->skipped]);
    }
}
