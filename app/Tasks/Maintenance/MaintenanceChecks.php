<?php

namespace App\Tasks\Maintenance;

use App\Enums\TaskRunStatus;
use App\Jobs\RunMaintenanceChecks;
use App\Models\MaintenanceCheckState;
use App\Models\MaintenanceMetric;
use App\Models\TaskRun;
use App\Support\QueryRow;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\Contracts\MaintenanceCheck;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\QueuedJobs;
use App\Tasks\RunFailure;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * Runs the maintenance checks and remembers where each stands. A run leaves
 * its outcome in the check's own row; the task history hears only of a run
 * that noted something or broke, so a quiet check every quarter of an hour
 * adds nothing to it.
 */
final readonly class MaintenanceChecks
{
    public function __construct(private MaintenanceRegistry $registry) {}

    /** The task history name of a check's runs, its one spelling. */
    public static function historyName(string $code): string
    {
        return "check-{$code}";
    }

    /** A check already queued, running or completed in this window has no work to catch up. */
    public function queueWindow(MaintenanceWindow $window): void
    {
        $this->queue(array_keys($this->registry->applicable($window)), RunCause::Window, $window->previousRunAt(now()));
    }

    /** An admin may ask again after a check finishes, without waiting for the next window. */
    public function runNow(string $code): bool
    {
        return $this->queue([$code], RunCause::Admin);
    }

    /**
     * A pending row and its database job are one write. A synchronous
     * worker must run outside the transaction so SQLite can take a snapshot.
     *
     * @param  list<string>  $codes
     */
    private function queue(array $codes, RunCause $cause, ?Carbon $due = null): bool
    {
        if ($codes === []) {
            return false;
        }

        $database = QueuedJobs::table() !== null;
        $job = DB::transaction(function () use ($codes, $cause, $due, $database): ?RunMaintenanceChecks {
            $states = MaintenanceCheckState::query()->whereIn('code', $codes)->lockForUpdate()->get()
                ->keyBy(fn (MaintenanceCheckState $state): string => $state->code);
            $ready = [];

            foreach ($codes as $code) {
                if (self::due($states->get($code), $due)) {
                    $ready[] = $code;
                }
            }

            if ($ready === []) {
                return null;
            }

            $job = new RunMaintenanceChecks($ready, $cause, now()->toImmutable()->startOfSecond());
            $rows = array_map(fn (string $code): array => [
                'code' => $code,
                'status' => TaskRunStatus::Pending->value,
                'run_id' => $job->runId,
                'started_at' => null,
            ], $ready);
            MaintenanceCheckState::query()->upsert($rows, ['code'], ['status', 'run_id', 'started_at']);

            if ($database) {
                dispatch($job);
            }

            return $job;
        });

        if ($job !== null && ! $database) {
            try {
                dispatch($job);
            } catch (Throwable $e) {
                self::abandon($job->runId);
                throw $e;
            }
        }

        return $job !== null;
    }

    private static function due(?MaintenanceCheckState $state, ?CarbonInterface $due): bool
    {
        return $state === null || (! $state->isInFlight() && ($due === null || $state->checked_at === null || $state->checked_at->lt($due)));
    }

    /**
     * One run of each check, in the order given, under the run's id.
     *
     * @param  list<string>  $codes
     */
    public function perform(string $runId, array $codes, RunCause $cause = RunCause::Window, ?CarbonImmutable $queuedAt = null): void
    {
        $checks = array_intersect_key($this->registry->applicable(), array_flip($codes));

        // Queued before their module was switched off: nothing is left to look after.
        MaintenanceCheckState::query()->whereIn('code', array_diff($codes, array_keys($checks)))->delete();

        $states = MaintenanceCheckState::query()
            ->whereIn('code', array_keys($checks))
            ->get()
            ->keyBy(fn (MaintenanceCheckState $state): string => $state->code);

        foreach ($codes as $code) {
            $check = $checks[$code] ?? null;

            if ($check === null) {
                continue;
            }

            $state = $states->get($code);
            if ($state !== null && ! self::canResume($state, $runId, $queuedAt)) {
                continue;
            }

            $lock = Cache::lock(self::lockName($code), RunMaintenanceChecks::TIMEOUT_SECONDS);

            // Another run of the same check (its window and a manual run) is
            // at work: it answers for both.
            if (! $lock->get()) {
                if ($state?->run_id === $runId && $state->status === TaskRunStatus::Pending) {
                    self::releaseReservation($state);
                }

                continue;
            }

            try {
                $this->performOne($state ?? new MaintenanceCheckState(['code' => $code]), $runId, $check, $cause);
            } finally {
                $lock->release();
            }
        }
    }

    /** A later manual run may have superseded a finished part of this window. */
    private static function canResume(MaintenanceCheckState $state, string $runId, ?CarbonImmutable $queuedAt): bool
    {
        if ($state->run_id === $runId) {
            return $state->isInFlight();
        }

        return self::due($state, $queuedAt);
    }

    /** At startup, before any worker runs, a synchronous job cannot still be alive. */
    public static function releaseOrphans(): void
    {
        $jobs = QueuedJobs::query();
        if ($jobs === null && config('queue.connections.'.config()->string('queue.default').'.driver') !== 'sync') {
            return;
        }

        $open = MaintenanceCheckState::query()->whereIn('status', TaskRunStatus::open())->get();
        if ($open->isEmpty()) {
            return;
        }

        // Every version carries the run UUID in the unencrypted job. Match
        // that literal alone, without deserializing a command at startup.
        $payloads = $jobs?->where('payload->displayName', RunMaintenanceChecks::class)
            ->get(['payload'])->map(fn (stdClass $row): string => QueryRow::text($row, 'payload'));

        foreach ($open as $state) {
            $id = $state->run_id;
            if ($id !== null && $payloads?->contains(fn (string $payload): bool => str_contains($payload, $id))) {
                continue;
            }

            self::releaseReservation($state);
        }
    }

    /** Give back the last report without making a missed window look complete. */
    private static function releaseReservation(MaintenanceCheckState $state): void
    {
        $waiting = MaintenanceCheckState::query()->whereKey($state->id)->where('run_id', $state->run_id)
            ->where('status', $state->status);

        if ($state->checked_at === null) {
            $waiting->delete();

            return;
        }

        $waiting->update([
            'status' => $state->error === null ? TaskRunStatus::Success : TaskRunStatus::Failure,
            'run_id' => null,
            'started_at' => null,
        ]);
    }

    /**
     * A run the worker gave up on (killed with its timeout or with the
     * worker): the check it left at work ends as broken, in its row and in
     * the history. Only its own: a check another run has taken since is that
     * run's to end. Static, because a failed job is handed no container to
     * build this service with.
     */
    public static function abandon(string $runId): void
    {
        $states = MaintenanceCheckState::query()
            ->where('run_id', $runId)
            ->whereIn('status', TaskRunStatus::open())
            ->get();

        foreach ($states as $state) {
            // A worker can report exhausted attempts days later. A pending
            // row was last written when its job was queued.
            $attemptedAt = $state->status === TaskRunStatus::Started ? $state->started_at : $state->updated_at;
            $state->fill([
                'status' => TaskRunStatus::Failure,
                'error' => RunFailure::unexpected()->stored(),
                'checked_at' => $attemptedAt,
            ])->save();

            self::remember($state->code, RunFailure::unexpected(), [], failed: true);
        }
    }

    /**
     * The windows a check of which has not run since the window was last
     * due — the scheduler slept through it (a host off at night, a late
     * start). A check queued or at work is on its way already.
     *
     * @return list<MaintenanceWindow>
     */
    public function overdueWindows(Carbon $now): array
    {
        $states = MaintenanceCheckState::query()->get()->keyBy(fn (MaintenanceCheckState $state): string => $state->code);
        $overdue = [];

        foreach (MaintenanceWindow::cases() as $window) {
            $due = $window->previousRunAt($now);

            foreach (array_keys($this->registry->applicable($window)) as $code) {
                $state = $states->get($code);

                if (self::due($state, $due)) {
                    $overdue[] = $window;

                    break;
                }
            }
        }

        return $overdue;
    }

    private function performOne(MaintenanceCheckState $state, string $runId, MaintenanceCheck $check, RunCause $cause): void
    {
        $previous = CheckLine::listFromStored($state->result);
        // Reuse a finished backup only within its own window. After the
        // next deadline a restarted worker must take a fresh snapshot.
        $startedAt = now();
        if ($state->run_id === $runId && $state->status === TaskRunStatus::Started
            && $state->started_at?->gte($check->window()->previousRunAt($startedAt))) {
            $startedAt = $state->started_at;
        }

        $state->fill(['status' => TaskRunStatus::Started, 'run_id' => $runId, 'started_at' => $startedAt])->save();
        $report = new CheckReport($previous, $cause, $startedAt->toImmutable());
        $error = null;

        // One check breaking must not take the others with it: its row says
        // it broke, the log has the rest.
        try {
            $check->run($report);
        } catch (Throwable $e) {
            report($e);
            $error = RunFailure::of($e);
        }

        $state->fill([
            'status' => $error === null ? TaskRunStatus::Success : TaskRunStatus::Failure,
            'result' => array_map(fn (CheckLine $line): array => $line->stored(), $report->lines()),
            'error' => $error?->stored(),
            'checked_at' => now(),
        ])->save();

        $this->keepMeasures($report);
        $notes = $report->notes();

        if ($error !== null) {
            self::remember($state->code, $error, $notes, failed: true);
        } elseif ($notes !== []) {
            self::remember($state->code, $notes[0], array_slice($notes, 1), failed: false);
        }
    }

    /** What the run measured, for the weekly report; a check that broke keeps what it measured before it did. */
    private function keepMeasures(CheckReport $report): void
    {
        $at = now();
        $rows = [];

        foreach ($report->measures() as $code => $value) {
            $rows[] = ['code' => $code, 'value' => $value, 'recorded_at' => $at];
        }

        if ($rows !== []) {
            MaintenanceMetric::query()->insert($rows);
        }
    }

    /**
     * A run worth the task history, finished as it ended.
     *
     * @param  list<TaskLine>  $details
     */
    private static function remember(string $code, TaskLine $summary, array $details, bool $failed): void
    {
        $noted = array_map(fn (TaskLine $line): string => $line->wording(), $details);
        $run = TaskRun::queueTask(self::historyName($code));
        $run->markStarted();

        if ($failed) {
            $run->markFailure($summary->wording(), details: $noted);
        } else {
            $run->markSuccess($summary->wording(), details: $noted);
        }
    }

    /** The lock a run of the check holds while it works. */
    public static function lockName(string $code): string
    {
        return "maintenance-check:{$code}";
    }
}
