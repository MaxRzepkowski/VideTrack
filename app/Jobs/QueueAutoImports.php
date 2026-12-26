<?php

namespace App\Jobs;

use App\Integrations\Import\Contracts\ReadsFromConnection;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\DueAutoImports;
use App\Integrations\Import\ImportSourceRegistry;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use App\Tasks\TaskName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every quarter hour: queues an import for every connection with
 * auto-import on whose source is due (each source sets its own pace). Data only comes in — the
 * connections read, nothing is written back.
 *
 * A connection the service let go of (expired) waits for the user; one
 * whose run is still queued or running is not given a second.
 */
class QueueAutoImports implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    // The worker's default, stated: the overlap lock lapses with it.
    public int $timeout = 60;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    public function __construct(private readonly TaskRun $taskRun) {}

    public static function queueTask(): void
    {
        self::dispatch(TaskRun::queueTask(TaskName::AutoImport->value));
    }

    public function handle(ImportSourceRegistry $sources, DueAutoImports $due): void
    {
        $this->taskRun->markStarted();

        $queued = 0;

        foreach ($sources->all() as $source) {
            if (! $source instanceof ReadsFromConnection) {
                continue;
            }

            foreach ($due->of($source) as $connection) {
                RunImport::queueTask($connection->user, $source->code(), ImportInput::connection($connection->id), ImportSelection::everything());
                $queued++;
            }
        }

        $this->taskRun->markSuccess(__('tasks.summary_auto_imports', ['count' => $queued]));
    }
}
