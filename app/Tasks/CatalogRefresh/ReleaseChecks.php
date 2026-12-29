<?php

namespace App\Tasks\CatalogRefresh;

use App\Enums\TaskRunStatus;
use App\Jobs\NotifyTodaysReleases;
use App\Models\TaskRun;
use App\Tasks\TaskName;
use Illuminate\Support\Facades\DB;

/**
 * A late start can put the morning announcements ahead of the first batch.
 * Send what is known, then look for new releases when a batch catches up.
 * The notification memory still owns deduplication.
 */
final class ReleaseChecks
{
    public static function requestForOpenRefreshes(string $day): void
    {
        TaskRun::query()->inFlight(TaskName::RefreshCatalog)->update(['release_check_on' => $day]);
    }

    /** A pending job will see the fresh data. One already running may have missed it. */
    public static function queueIfRequested(TaskRun $refresh): void
    {
        DB::transaction(function () use ($refresh): void {
            $requested = TaskRun::query()->whereKey($refresh->id)->where('release_check_on', today()->toDateString())
                ->update(['release_check_on' => null]);

            if ($requested && ! TaskRun::query()->inFlight(TaskName::NotifyReleases)->where('status', TaskRunStatus::Pending)->exists()) {
                NotifyTodaysReleases::queueTask();
            }
        });
    }
}
