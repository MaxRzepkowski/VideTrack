<?php

namespace App\Jobs;

use App\Catalog\IssueReleaseChecks;
use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\CatalogRefresh\ReleaseChecks;
use App\Tasks\TaskName;
use App\Tracking\Surfaces\TodaysReleases;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The daily date-reached events: today's releases of every user's tracked
 * titles, announced by {@see TodaysReleases}. "Today" is the instance's day,
 * one morning run for every account: a household shares one zone. An episode
 * with a broadcast slot counts on the day it airs on the account's clock, as
 * the calendar shows it; an account in another zone may hear of it the
 * evening before its own morning.
 */
class NotifyTodaysReleases implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    // The worker's default, stated: the overlap lock lapses with it.
    public int $timeout = 60;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    public function __construct(private readonly TaskRun $taskRun) {}

    /** Creates the pending task_runs record and queues the job. */
    public static function queueTask(): void
    {
        self::dispatch(TaskRun::queueTask(TaskName::NotifyReleases->value));
    }

    public function handle(TodaysReleases $releases): void
    {
        $this->taskRun->markStarted();

        $today = today()->toDateString();
        ReleaseChecks::requestForOpenRefreshes($today);
        $issues = $releases->pendingIssues($today);
        $created = 0;
        $users = 0;
        $failure = null;

        foreach (User::query()->get() as $user) {
            if (! $releases->wantedBy($user)) {
                continue;
            }

            // One user's pings breaking does not leave everyone after them
            // without theirs; the first failure still fails the run below.
            try {
                $created += $releases->announce($user, $today);
                $users++;
            } catch (Throwable $e) {
                if ($failure === null) {
                    $failure = $e;
                } else {
                    report($e);
                }
            }
        }

        // Today's releases are told only today: the run is tried again, and
        // a ping already written is not written twice.
        if ($failure !== null) {
            throw $failure;
        }

        IssueReleaseChecks::confirmed($issues, $today);
        $this->taskRun->markSuccess(__('tasks.summary_release_notifications', ['created' => $created, 'users' => $users]));
    }
}
