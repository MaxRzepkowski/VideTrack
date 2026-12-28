<?php

namespace App\Jobs;

use App\Integrations\Connections\ConnectionExpired;
use App\Integrations\Connections\ExpireConnection;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\ImportConnections;
use App\Integrations\Import\ImportInputKind;
use App\Integrations\Import\ImportPostponed;
use App\Integrations\Import\ImportRunner;
use App\Integrations\Import\ImportSourceRegistry;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\HandsOverWork;
use App\Jobs\Concerns\RunsAsTask;
use App\Library\MutationContext;
use App\Library\MutationSource;
use App\Models\ServiceConnection;
use App\Models\TaskRun;
use App\Models\User;
use App\Support\NotFoundAtService;
use App\Support\ServiceBusy;
use App\Support\ServiceRejected;
use App\Tasks\RunFailure;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * One import run, whatever the source, on the queue: the ImportRunner reads
 * and writes, this job holds the task run (progress and the outcome land in
 * task_runs under import-{code}), the source the run is stamped with, and
 * the uploaded file until the run is over.
 */
class RunImport implements CarriesTaskRun, HandsOverWork, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    /**
     * A cold import resolves every show tree at the provider, which takes
     * far longer than the 60-second default. queue.database.retry_after
     * must stay above this, or a slow import gets re-delivered mid-run.
     */
    public const TIMEOUT_SECONDS = 3600;

    public int $timeout = self::TIMEOUT_SECONDS;

    /**
     * One retry, so an import killed mid-run (worker restart during a
     * deploy) resumes on its own; re-running is safe because every insert
     * is idempotent.
     */
    public int $maxExceptions = 2;

    /**
     * The longest wait a busy service may ask for and still have the run
     * come back on its own, and how many such waits one run takes; past
     * either (a daily limit) the run ends and says so.
     */
    public const LONGEST_BUSY_WAIT_SECONDS = ImportPostponed::LONGEST_WAIT_SECONDS;

    public const MOST_BUSY_WAITS = 6;

    /** How many times this run has already waited for a busy service. */
    private int $busyWaits = 0;

    /** The copy that carries the run on after a busy service's wait, once this job lets go of the run. */
    private ?self $following = null;

    public function __construct(
        private readonly TaskRun $taskRun,
        private readonly string $source,
        private readonly ImportInput $input,
        private readonly ImportSelection $selection,
    ) {}

    public static function queueTask(User $user, string $source, ImportInput $input, ImportSelection $selection): void
    {
        self::dispatch(TaskRun::queueTask(ImportSourceRegistry::taskName($source), $user->id), $source, $input, $selection);
    }

    public function handle(
        ImportSourceRegistry $sources,
        ImportRunner $runner,
        MutationContext $mutations,
        ExpireConnection $expire,
    ): void {
        // Everything this job writes is stamped as an import, so consumers can
        // tell a restored account from the user acting title by title.
        try {
            $mutations->run(
                MutationSource::import($this->source),
                fn () => $this->import($sources, $runner),
            );
        } catch (ConnectionExpired $e) {
            $this->finish(function (?ServiceConnection $connection) use ($expire, $e): void {
                if ($connection !== null) {
                    $expire->execute($connection, $e->getMessage());
                }

                $this->taskRun->markFailure($e->wording($this->locale()));
            });
        } catch (ServiceBusy $e) {
            $this->waitOrEnd($e->retryAfterSeconds, $e->wording($this->locale()));
        } catch (ImportPostponed $e) {
            $this->waitOrEnd($e->retryAfterSeconds, $e->wording($this->locale()));
        } catch (ServiceRejected|NotFoundAtService $e) {
            // Answered as well: asking again would get the same answer, so
            // the run ends here instead of being retried.
            $this->endWith($e->wording($this->locale()));
        }
    }

    public function handOver(): ?object
    {
        return $this->following;
    }

    /**
     * Asked to wait: a fresh copy of the run comes back once the service's
     * window passes and re-reads what it had read (every insert is
     * idempotent). Not a release: waiting is not failing, and a release would
     * spend the worker's tries. A wait too long, or one too many, ends the
     * run with $reason.
     */
    private function waitOrEnd(int $seconds, string $reason): void
    {
        if (ImportConnections::changed($this->input, $this->taskRun->user_id)) {
            $this->stopAfterChange();

            return;
        }

        if ($seconds <= self::LONGEST_BUSY_WAIT_SECONDS && $this->busyWaits < self::MOST_BUSY_WAITS) {
            $later = $this->postponed();
            $later->busyWaits++;
            $this->following = $later->delay($seconds);

            return;
        }

        $this->endWith($reason);
    }

    /** The run ends with $reason, shown on the run and on its connection. */
    private function endWith(string $reason): void
    {
        $this->finish(function (?ServiceConnection $connection) use ($reason): void {
            $connection?->update(['last_error' => $reason]);
            $this->taskRun->markFailureIfOpen($reason);
        });
    }

    private function import(ImportSourceRegistry $sources, ImportRunner $runner): void
    {
        $this->taskRun->markStarted();

        if (ImportConnections::changed($this->input, $this->taskRun->user_id)) {
            $this->stopAfterChange();

            return;
        }

        // The input is discarded once the run is over, never on the way out of
        // an exception: the retry needs the file. failed() discards it after
        // the last attempt.
        $user = $this->taskRun->user()->firstOrFail();

        if ($this->input->kind === ImportInputKind::File && ! is_file($this->input->filePath())) {
            $this->taskRun->markFailure(__('import.run_file_gone', [], $user->preferredLocale()));

            return;
        }

        $outcome = $runner->run($user, $sources->get($this->source), $this->input, $this->selection, $this->taskRun);

        if (! $outcome->finished) {
            $this->endWith($outcome->summary);

            return;
        }

        $this->finish(function (?ServiceConnection $connection) use ($outcome): void {
            $connection?->update([
                ...($outcome->retryRange ? [] : ['state' => $outcome->readPosition]),
                'last_imported_at' => now(),
                'last_error' => null,
            ]);
            $this->taskRun->markSuccess($outcome->summary, $outcome->errors);
        });
    }

    /** As every task job words it (RunsAsTask): a raw exception's message stays in the log. */
    public function failed(Throwable $exception): void
    {
        $this->endWith(RunFailure::of($exception)->wording($this->locale()));
    }

    private function stopAfterChange(): void
    {
        $this->taskRun->markFailureIfOpen(__('import.run_connection_changed', [], $this->locale()));
    }

    /**
     * The connection and task must agree on how the run ended. Hold the
     * connection only for the final writes, after all network requests.
     *
     * @param  Closure(?ServiceConnection): void  $write
     */
    private function finish(Closure $write): void
    {
        if ($this->input->kind !== ImportInputKind::Connection) {
            $write(null);
            $this->discardInput();

            return;
        }

        DB::transaction(function () use ($write): void {
            if ($this->taskRun->refresh()->status->isFinished()) {
                return;
            }

            $connection = ServiceConnection::query()
                ->where('user_id', $this->taskRun->user_id)
                ->lockForUpdate()
                ->find($this->input->connectionId);
            if (! $this->input->matches($connection)) {
                $this->stopAfterChange();

                return;
            }

            $write($connection);
        });
    }

    /** The language the run reports in: its user's. */
    private function locale(): string
    {
        return $this->taskRun->user()->firstOrFail()->preferredLocale();
    }

    private function discardInput(): void
    {
        if ($this->input->kind === ImportInputKind::File) {
            File::delete($this->input->filePath());
        }
    }
}
