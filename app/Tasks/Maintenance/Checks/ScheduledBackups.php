<?php

namespace App\Tasks\Maintenance\Checks;

use App\Support\Bytes;
use App\Support\Database\BackupFailed;
use App\Support\Database\BackupManifest;
use App\Support\Database\SqliteFile;
use App\Support\DiskSpace;
use App\Tasks\Backups\BackupDirectory;
use App\Tasks\Backups\BackupRow;
use App\Tasks\Backups\BackupSeries;
use App\Tasks\Backups\Retention;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Contracts\MaintenanceCheck;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\MaintenanceWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/**
 * The nightly backup of a SQLite database: the whole of it, compressed, with
 * a manifest a restore checks it against. A new backup is written whole and
 * checked before the oldest go, so a night that fails loses none of the
 * nights before; one that would fill the disk is not started. Another engine
 * is backed up with its own tools.
 */
final readonly class ScheduledBackups implements MaintenanceCheck
{
    public const CODE = 'backups';

    /** The copy is written uncompressed first, then compressed beside it: room for both. */
    private const DISK_NEEDED_PER_USED_BYTE = 2;

    public function __construct(
        private ?SqliteFile $database,
        private BackupDirectory $directory,
        private Retention $retention,
        private DiskSpace $disk,
    ) {}

    public function label(): string
    {
        return __('tasks.backups');
    }

    public function window(): MaintenanceWindow
    {
        return MaintenanceWindow::Backup;
    }

    public function order(): int
    {
        return 10;
    }

    public function applies(): bool
    {
        return $this->database !== null && config()->boolean('tracker.backups.enabled');
    }

    public function run(CheckReport $report): void
    {
        $database = $this->database;

        if ($database === null) {
            return;
        }

        $series = $this->directory->database();
        $writable = $this->directory->prepare();

        if (! $writable) {
            $place = ['path' => $this->directory->path];
            $report->add(self::line(BackupRow::Directory, new TaskLine('tasks.backup_directory_not_writable', $place), CheckLevel::Problem, new TaskLine('tasks.backups_cannot_be_written', $place)));
        } elseif ($this->backUp($report, $database, $series)) {
            $series->prune($this->retention);
        }

        $report->add($this->last($series->newestMadeAt()));

        if ($writable) {
            $this->whereTheyLie($report, $database);
        }
    }

    /** Answers whether a backup was made. */
    private function backUp(CheckReport $report, SqliteFile $database, BackupSeries $series): bool
    {
        $series->clearUnfinished();
        $needed = self::DISK_NEEDED_PER_USED_BYTE * $database->usage()->usedBytes();
        $free = $this->disk->free($this->directory->path);

        if ($free !== null && $free < $needed) {
            $space = ['need' => Bytes::megabytes($needed), 'free' => Bytes::megabytes($free)];
            $report->add(self::line(BackupRow::Database, new TaskLine('tasks.backup_database_no_disk', $space), CheckLevel::Problem, new TaskLine('tasks.backup_skipped_no_disk', $space)));

            return false;
        }

        $madeAt = now()->toImmutable();
        $backup = $series->pathFor($madeAt);

        try {
            $sha256 = $database->compressedCopy($backup);
        } catch (BackupFailed $e) {
            // The log keeps what SQLite or the disk said; the row says what it means.
            report($e);
            $report->add(self::line(BackupRow::Database, new TaskLine('tasks.backup_database_failed'), CheckLevel::Problem, new TaskLine('tasks.the_nightly_backup_failed')));

            return false;
        }

        $this->writeManifest($backup, new BackupManifest(config()->string('tracker.version'), $this->lastMigration($database), $madeAt, $this->accounts($database), $sha256));
        $report->add(self::line(BackupRow::Database, new TaskLine('tasks.megabytes', ['size' => Bytes::megabytes(File::size($backup))])));

        return true;
    }

    /** The newest backup, and a problem once it is older than a missed night or two. */
    private function last(?CarbonImmutable $madeAt): CheckLine
    {
        if ($madeAt === null) {
            return self::line(BackupRow::Last, new TaskLine('tasks.backup_none_yet'), CheckLevel::Problem, new TaskLine('tasks.no_backup_was_made'));
        }

        $made = new TaskLine('tasks.backup_made_at', moments: ['time' => $madeAt]);

        return $madeAt->lt(now()->subHours(config()->integer('tracker.backups.overdue_after_hours')))
            ? self::line(BackupRow::Last, $made, CheckLevel::Problem, new TaskLine('tasks.the_last_backup_is_overdue', moments: ['time' => $madeAt]))
            : self::line(BackupRow::Last, $made);
    }

    /** Where the backups lie and how much room is left; a disk shared with the database is said, not warned of. */
    private function whereTheyLie(CheckReport $report, SqliteFile $database): void
    {
        $free = $this->disk->free($this->directory->path);

        $report->add(self::line(BackupRow::Directory, $free === null
            ? new TaskLine('tasks.backup_directory_path', ['path' => $this->directory->path])
            : new TaskLine('tasks.backup_directory_free', ['path' => $this->directory->path, 'free' => Bytes::megabytes($free)])));

        $shared = $this->directory->sharesDiskWith($database->path());

        if ($shared !== null) {
            $report->add($shared
                ? self::line(BackupRow::Disk, new TaskLine('tasks.backup_disk_shared'), details: [new TaskLine('tasks.copy_the_backups_elsewhere_too')])
                : self::line(BackupRow::Disk, new TaskLine('tasks.backup_disk_separate')));
        }
    }

    /** Written beside the backup the same way: whole under its name, or not at all. */
    private function writeManifest(string $backup, BackupManifest $manifest): void
    {
        $path = BackupManifest::pathFor($backup);
        File::put("{$path}.part", json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        chmod("{$path}.part", SqliteFile::OWNER_ONLY);
        File::move("{$path}.part", $path);
    }

    /** Read from the database backed up, which a restore brings back to this migration. */
    private function lastMigration(SqliteFile $database): ?string
    {
        $name = $database->connection()->table('migrations')->orderByDesc('migration')->value('migration');

        return is_string($name) ? $name : null;
    }

    private function accounts(SqliteFile $database): int
    {
        return $database->connection()->table('users')->count();
    }

    /**
     * @param  list<TaskLine>  $details
     */
    private static function line(BackupRow $row, TaskLine $state, CheckLevel $level = CheckLevel::Ok, ?TaskLine $sentence = null, array $details = []): CheckLine
    {
        return CheckLine::row($row->value, $row->label(), $state, $level, $sentence, $details);
    }
}
