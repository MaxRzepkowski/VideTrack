<?php

namespace App\Tasks\Maintenance\Checks;

use App\Models\Company;
use App\Models\MediaItem;
use App\Models\Person;
use App\Support\Bytes;
use App\Support\Database\DataVolume;
use App\Support\DiskSpace;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Contracts\MaintenanceCheck;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\Health\HealthMetric;
use App\Tasks\Maintenance\MaintenanceWindow;

/**
 * The instance's size, read each night after the clean-ups: what its data and
 * its storage take up, the room left beside them and how many titles, people
 * and companies the catalogue holds. The weekly report compares each with a week before; the database
 * file's own size is measured by its weekly upkeep, which reads it anyway.
 */
final readonly class HealthSnapshot implements MaintenanceCheck
{
    public const CODE = 'health-snapshot';

    public function __construct(
        private DataVolume $volume,
        private DiskSpace $disk,
    ) {}

    public function label(): string
    {
        return __('tasks.health_snapshot');
    }

    public function window(): MaintenanceWindow
    {
        return MaintenanceWindow::Nightly;
    }

    /** After the night's clean-ups, so it reads what they left. */
    public function order(): int
    {
        return 100;
    }

    public function applies(): bool
    {
        return true;
    }

    public function run(CheckReport $report): void
    {
        $this->bytes($report, HealthMetric::InstanceBytes, $this->disk->used([$this->volume->path, storage_path()]));

        $free = $this->disk->free($this->volume->path);

        if ($free !== null) {
            $this->bytes($report, HealthMetric::DiskFreeBytes, $free);
        }

        $this->count($report, HealthMetric::Titles, MediaItem::query()->whereNull('parent_id')->count());
        $this->count($report, HealthMetric::People, Person::query()->count());
        $this->count($report, HealthMetric::Companies, Company::query()->count());
    }

    private function bytes(CheckReport $report, HealthMetric $metric, int $bytes): void
    {
        $report->measure($metric, $bytes);
        $report->add(CheckLine::row($metric->value, $metric->label(), new TaskLine('tasks.megabytes', ['size' => Bytes::megabytes($bytes)])));
    }

    private function count(CheckReport $report, HealthMetric $metric, int $count): void
    {
        $report->measure($metric, $count);
        $report->add(CheckLine::row($metric->value, $metric->label(), new TaskLine('tasks.health_count', ['count' => $count])));
    }
}
