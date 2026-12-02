<?php

namespace App\Tasks\Maintenance\Checks;

use App\Support\Bytes;
use App\Support\Database\DataVolume;
use App\Support\Database\SqliteFile;
use App\Support\Database\SqliteUsage;
use App\Support\DiskSpace;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Contracts\MaintenanceCheck;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\Health\HealthMetric;
use App\Tasks\Maintenance\MaintenanceWindow;
use App\Tasks\Maintenance\SqliteUpkeepRow;
use Illuminate\Support\Facades\Queue;

/**
 * The weekly upkeep of a SQLite database: fresh statistics for the query
 * planner, and the file written anew without its unused pages once a clean-up
 * has left enough of them. The file never gets shorter otherwise. Compacting
 * holds the whole database while it works, so it waits for a week with
 * nothing in the queue and room on the disk rather than for either.
 */
final readonly class SqliteUpkeep implements MaintenanceCheck
{
    public const CODE = 'sqlite-upkeep';

    /** Compacting writes the database twice over: a temporary copy and the log the copy goes through. */
    private const DISK_NEEDED_PER_USED_BYTE = 2;

    public function __construct(
        private ?SqliteFile $file,
        private DataVolume $volume,
        private DiskSpace $disk,
    ) {}

    public function label(): string
    {
        return __('tasks.sqlite_upkeep');
    }

    public function window(): MaintenanceWindow
    {
        return MaintenanceWindow::Weekly;
    }

    public function order(): int
    {
        return 10;
    }

    public function applies(): bool
    {
        return $this->file !== null;
    }

    public function run(CheckReport $report): void
    {
        $file = $this->file;

        if ($file === null) {
            return;
        }

        $file->optimize();
        $before = $file->usage();
        [$level, $compaction] = $this->compactWhenWorthIt($file, $before);
        $after = $file->usage();
        $compacted = $after->fileBytes < $before->fileBytes;
        $report->measure(HealthMetric::DatabaseBytes, $after->fileBytes);

        $report->add(self::line(SqliteUpkeepRow::File, $compacted
            ? new TaskLine('tasks.sqlite_file_compacted', ['after' => Bytes::megabytes($after->fileBytes), 'before' => Bytes::megabytes($before->fileBytes)])
            : new TaskLine('tasks.megabytes', ['size' => Bytes::megabytes($after->fileBytes)])));
        $report->add(self::line(SqliteUpkeepRow::Unused, new TaskLine('tasks.sqlite_unused_share', [
            'size' => Bytes::megabytes($after->unusedBytes),
            'percent' => (int) round($after->unusedShare() * 100),
        ])));
        $report->add(self::line(SqliteUpkeepRow::Log, new TaskLine('tasks.megabytes', ['size' => Bytes::megabytes($after->logBytes)])));
        $report->add(self::line(SqliteUpkeepRow::Statistics, new TaskLine('tasks.sqlite_statistics_fresh')));
        $report->add(self::line(SqliteUpkeepRow::Compaction, $compaction, $level));

        if ($compacted) {
            $report->note('tasks.sqlite_compacted', ['before' => Bytes::megabytes($before->fileBytes), 'after' => Bytes::megabytes($after->fileBytes)]);
        }
    }

    /** @return array{CheckLevel, TaskLine} */
    private function compactWhenWorthIt(SqliteFile $file, SqliteUsage $usage): array
    {
        if ($usage->unusedShare() < config()->float('tracker.sqlite_upkeep.compact_from_share')
            || $usage->unusedBytes < Bytes::fromMegabytes(config()->integer('tracker.sqlite_upkeep.compact_from_megabytes'))) {
            return [CheckLevel::Ok, new TaskLine('tasks.sqlite_compaction_not_needed')];
        }

        // A run in the worker is the job it holds: only work waiting behind it counts.
        if (Queue::pendingSize() > 0) {
            return [CheckLevel::Ok, new TaskLine('tasks.sqlite_compaction_queue_busy')];
        }

        $needed = self::DISK_NEEDED_PER_USED_BYTE * $usage->usedBytes();
        $free = $this->disk->free($this->volume->path);

        if ($free !== null && $free < $needed) {
            return [CheckLevel::Warning, new TaskLine('tasks.sqlite_compaction_no_disk', ['need' => Bytes::megabytes($needed), 'free' => Bytes::megabytes($free)])];
        }

        $file->compact();

        return [CheckLevel::Ok, new TaskLine('tasks.sqlite_compaction_done')];
    }

    private static function line(SqliteUpkeepRow $row, TaskLine $state, CheckLevel $level = CheckLevel::Ok): CheckLine
    {
        return CheckLine::row($row->value, $row->label(), $state, $level);
    }
}
