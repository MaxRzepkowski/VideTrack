<?php

namespace App\Jobs;

use App\Actions\Media\RefreshCreatorRecords;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use App\Support\Sentences;
use App\Tasks\ProgressReporter;
use App\Tasks\TaskName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Keeps stored people and companies current — the entity counterpart of
 * the cycle in {@see RefreshCatalog}.
 *
 * Both tables are written on first sight and then trusted, because a request
 * must not spend a provider call on a row it already has. Without a sweep a
 * row keeps whatever the provider said the day it appeared — and when a
 * provider moves an image file, the dead path stays in the row: broken
 * portraits and logos on every card, while the entity's own page, rendered
 * from live data, looks perfectly fine.
 */
class RefreshEntityMetadata implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    /**
     * One rate-limited provider call per row, like the media sweep — and for
     * the same reason its ceiling matches the longest job in the app.
     */
    public int $timeout = 3600;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    public function __construct(private readonly TaskRun $taskRun) {}

    /** Creates the pending task_runs record and queues the job. */
    public static function queueTask(): void
    {
        self::dispatch(TaskRun::queueTask(TaskName::RefreshEntities->value));
    }

    public function handle(RefreshCreatorRecords $refresh): void
    {
        $this->taskRun->markStarted();

        $result = $refresh->execute(config()->string('tracker.default_locale'), new ProgressReporter($this->taskRun));

        $sentences = [__('tasks.summary_creators_refreshed', ['refreshed' => $result->refreshed, 'total' => $result->total])];

        if ($result->kept !== []) {
            $sentences[] = __('tasks.summary_creators_kept', ['count' => count($result->kept)]);
        }

        $this->taskRun->markSuccess(Sentences::joined($sentences), $result->errors, $result->kept);
    }
}
