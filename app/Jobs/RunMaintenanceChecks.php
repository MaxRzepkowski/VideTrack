<?php

namespace App\Jobs;

use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\RunCause;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * One run of maintenance checks, one after another: a window's, or the one
 * check an admin asked for.
 */
class RunMaintenanceChecks implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** A whole window's checks in one run; each check's lock lapses with it. */
    public const TIMEOUT_SECONDS = 600;

    public int $timeout = self::TIMEOUT_SECONDS;

    /** One restart after a worker stops. Completed checks keep their results. */
    public const ATTEMPTS = 2;

    public int $tries = self::ATTEMPTS;

    /** Marks the checks this run takes, so a run that dies ends only its own. */
    public readonly string $runId;

    /**
     * @param  list<string>  $codes
     */
    public function __construct(
        public readonly array $codes,
        public readonly RunCause $cause = RunCause::Window,
        private readonly ?CarbonImmutable $queuedAt = null,
    ) {
        $this->runId = (string) Str::uuid();
    }

    public function handle(MaintenanceChecks $checks): void
    {
        $checks->perform($this->runId, $this->codes, $this->cause, $this->queuedAt ?? null);
    }

    public function failed(Throwable $exception): void
    {
        MaintenanceChecks::abandon($this->runId);
    }
}
