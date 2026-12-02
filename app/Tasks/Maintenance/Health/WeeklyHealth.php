<?php

namespace App\Tasks\Maintenance\Health;

use App\Enums\TaskRunStatus;
use App\Models\MaintenanceMetric;
use App\Models\TaskRun;
use App\Tasks\Maintenance\Health\Data\HealthGroup;
use App\Tasks\Maintenance\Health\Data\HealthRow;
use App\Tasks\TaskName;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use LogicException;

/**
 * What changed on the instance since a week before, for its admin: the
 * database and the disk, the catalogue, the tasks and the clean-ups. A level
 * is compared with its reading a week earlier, a flow is added up over the
 * week and compared with the week before ({@see MetricReading}). A part with
 * nothing measured yet is left out. The page writes the numbers.
 */
final readonly class WeeklyHealth
{
    private const WEEK_DAYS = 7;

    /** A nightly reading a little younger than a week still stands for a week before: the night's runs start at different minutes. */
    private const WEEK_SLACK_HOURS = 12;

    /**
     * @return list<HealthGroup>
     */
    public function groups(): array
    {
        // Two weeks back and a day over: a flow sets this week against the
        // last, a level its latest reading against one a week older.
        $readings = MaintenanceMetric::query()
            ->where('recorded_at', '>', now()->subDays(2 * self::WEEK_DAYS + 1))
            ->orderBy('recorded_at')
            ->get()
            ->groupBy(fn (MaintenanceMetric $reading): string => $reading->code->value);

        $groups = [
            new HealthGroup(__('tasks.health_group_storage'), $this->rows($readings, [HealthMetric::DatabaseBytes, HealthMetric::InstanceBytes, HealthMetric::DiskFreeBytes])),
            new HealthGroup(__('tasks.health_group_catalog'), $this->rows($readings, [HealthMetric::Titles, HealthMetric::People, HealthMetric::Companies])),
            new HealthGroup(__('tasks.health_group_tasks'), $this->tasks()),
            new HealthGroup(__('tasks.health_group_cleanup'), $this->rows($readings, [HealthMetric::ExpiredRemoved, HealthMetric::OrphansRemoved])),
        ];

        return array_values(array_filter($groups, fn (HealthGroup $group): bool => $group->rows !== []));
    }

    /**
     * @param  SupportCollection<string, Collection<int, MaintenanceMetric>>  $readings  by metric, the oldest first
     * @param  list<HealthMetric>  $metrics
     * @return list<HealthRow>
     */
    private function rows(SupportCollection $readings, array $metrics): array
    {
        $rows = [];

        foreach ($metrics as $metric) {
            $own = $readings->get($metric->value);

            if ($own === null) {
                continue;
            }

            $rows[] = match ($metric->reading()) {
                MetricReading::Level => $this->level($metric, $own),
                MetricReading::Flow => $this->flow($metric, $own),
            };
        }

        return array_values(array_filter($rows));
    }

    /**
     * The latest reading against the latest one a week before it.
     *
     * @param  Collection<int, MaintenanceMetric>  $readings  the oldest first, at least one
     */
    private function level(HealthMetric $metric, Collection $readings): ?HealthRow
    {
        $latest = $readings->last();

        if ($latest === null) {
            return null;
        }

        $weekBefore = $this->weekBefore($latest->recorded_at);
        $before = $readings->last(fn (MaintenanceMetric $reading): bool => $reading->recorded_at->lte($weekBefore));

        return $this->row($metric, $latest->value, $before?->value);
    }

    /**
     * The week's readings added up, against the week before's.
     *
     * @param  Collection<int, MaintenanceMetric>  $readings
     */
    private function flow(HealthMetric $metric, Collection $readings): ?HealthRow
    {
        $weekAgo = now()->subDays(self::WEEK_DAYS);
        $twoWeeksAgo = now()->subDays(2 * self::WEEK_DAYS);
        $thisWeek = $readings->filter(fn (MaintenanceMetric $reading): bool => $reading->recorded_at->gt($weekAgo));
        $weekBefore = $readings->filter(fn (MaintenanceMetric $reading): bool => $reading->recorded_at->gt($twoWeeksAgo) && $reading->recorded_at->lte($weekAgo));

        if ($thisWeek->isEmpty()) {
            return null;
        }

        return $this->row($metric, $this->total($thisWeek), $weekBefore->isEmpty() ? null : $this->total($weekBefore));
    }

    /**
     * The runs that failed this week against the week before, and how long
     * the latest nightly refresh of the catalogue took against one a week
     * earlier: read from the task history, which keeps longer than that.
     *
     * @return list<HealthRow>
     */
    private function tasks(): array
    {
        $weekAgo = now()->subDays(self::WEEK_DAYS);
        $failed = $this->failedBetween($weekAgo, now());
        $hasWeekBefore = TaskRun::query()->where('queued_at', '<=', $weekAgo)->exists();

        $rows = [new HealthRow(
            __('tasks.health_failed_runs'),
            HealthUnit::Count,
            $failed,
            $hasWeekBefore ? $failed - $this->failedBetween(now()->subDays(2 * self::WEEK_DAYS), $weekAgo) : null,
        )];

        $latest = $this->refreshRun(now());

        if ($latest !== null) {
            $before = $this->refreshRun($this->weekBefore($latest->queued_at));
            $minutes = $this->minutes($latest);

            $rows[] = new HealthRow(__('tasks.health_nightly_refresh'), HealthUnit::Minutes, $minutes, $before === null ? null : $minutes - $this->minutes($before));
        }

        return $rows;
    }

    private function failedBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        return TaskRun::query()
            ->where('status', TaskRunStatus::Failure)
            ->where('finished_at', '>', $from)
            ->where('finished_at', '<=', $to)
            ->count();
    }

    /** The latest finished nightly refresh of the catalogue queued by `$by`. */
    private function refreshRun(CarbonInterface $by): ?TaskRun
    {
        return TaskRun::query()
            ->where('name', TaskName::RefreshCatalog->value)
            ->where('status', TaskRunStatus::Success)
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->where('queued_at', '<=', $by)
            ->latest('queued_at')
            ->first();
    }

    private function minutes(TaskRun $run): int
    {
        if ($run->started_at === null || $run->finished_at === null) {
            throw new LogicException('A finished refresh was asked for: it has both ends.');
        }

        return (int) round($run->started_at->diffInSeconds($run->finished_at) / 60);
    }

    /**
     * @param  Collection<int, MaintenanceMetric>  $readings
     */
    private function total(Collection $readings): int
    {
        return $readings->sum(fn (MaintenanceMetric $reading): int => $reading->value);
    }

    private function row(HealthMetric $metric, int $now, ?int $before): HealthRow
    {
        return new HealthRow(__($metric->label()), $metric->unit(), $now, $before === null ? null : $now - $before);
    }

    private function weekBefore(CarbonInterface $moment): CarbonInterface
    {
        return $moment->copy()->subDays(self::WEEK_DAYS)->addHours(self::WEEK_SLACK_HOURS);
    }
}
