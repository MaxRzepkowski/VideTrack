<?php

namespace App\Jobs\Concerns;

use App\Tasks\AbandonedRuns;

/**
 * A queued job that does the work of one task run. The queue entry says
 * which run it is, so a run whose job left the queue can be told from one
 * still waiting or at work ({@see AbandonedRuns}).
 */
interface CarriesTaskRun
{
    public function taskRunId(): int;
}
