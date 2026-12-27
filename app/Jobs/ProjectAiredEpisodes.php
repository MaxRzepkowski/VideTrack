<?php

namespace App\Jobs;

use App\Jobs\Concerns\CarriesTaskRun;
use App\Jobs\Concerns\RunsAsTask;
use App\Library\DayTurns;
use App\Models\TaskRun;
use App\Tasks\TaskName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every account whose day has turned has its titles with an episode out in
 * the last days worked out again ({@see DayTurns}); a title whose count did
 * not move writes nothing.
 */
class ProjectAiredEpisodes implements CarriesTaskRun, ShouldQueue
{
    use Dispatchable, Queueable, RunsAsTask;

    public int $timeout = 600;

    public int $maxExceptions = self::BREAKS_ALLOWED;

    public function __construct(private readonly TaskRun $taskRun) {}

    public static function queueTask(): void
    {
        self::dispatch(TaskRun::queueTask(TaskName::ProjectAiredEpisodes->value));
    }

    public function handle(DayTurns $days): void
    {
        $this->taskRun->markStarted();

        $projected = $days->project();
        $titles = count(array_unique(array_merge([], ...array_values($projected))));
        $accounts = count($projected);

        $this->taskRun->markSuccess(__('tasks.summary_aired_episodes', ['titles' => $titles, 'accounts' => $accounts]));
    }
}
