<?php

namespace App\Tasks\Maintenance;

use App\Support\Database\DataVolume;
use App\Support\Database\SqliteFile;
use App\Support\DiskSpace;
use App\Tasks\Attention\AttentionRegistry;
use App\Tasks\Attention\LoopbackAppUrl;
use App\Tasks\Attention\LowDiskSpace;
use App\Tasks\Attention\NewRelease;
use App\Tasks\Attention\ProblemsFromChecks;
use App\Tasks\Attention\RecentlyFailedJobs;
use App\Tasks\Attention\StalledProcesses;
use App\Tasks\Attention\StorageSetup;
use App\Tasks\Backups\AccountBackups;
use App\Tasks\Backups\BackupDirectory;
use App\Tasks\Backups\Retention;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\Maintenance\Checks\HealthSnapshot;
use App\Tasks\Maintenance\Checks\OrphanSweep;
use App\Tasks\Maintenance\Checks\ProviderProbe;
use App\Tasks\Maintenance\Checks\ScheduledBackups;
use App\Tasks\Maintenance\Checks\SqliteUpkeep;
use App\Tasks\Updates\SourceReleases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * The upkeep of the instance itself: its maintenance checks and what needs
 * the admin, beside what its modules register from their own service
 * providers.
 */
final class MaintenanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(MaintenanceRegistry::class, function (MaintenanceRegistry $checks): void {
            $checks->register(ProviderProbe::CODE, ProviderProbe::class);
            $checks->register(OrphanSweep::CODE, OrphanSweep::class);
            $checks->register(ExpiredDataCleanup::CODE, ExpiredDataCleanup::class);
            $checks->register(SqliteUpkeep::CODE, SqliteUpkeep::class);
            $checks->register(ScheduledBackups::CODE, ScheduledBackups::class);
            $checks->register(HealthSnapshot::CODE, HealthSnapshot::class);
        });
        // The database of the default connection; an engine other than SQLite has no file to look after.
        $this->app->bind(SqliteUpkeep::class, fn (): SqliteUpkeep => new SqliteUpkeep(SqliteFile::of(DB::connection()), $this->app->make(DataVolume::class), $this->app->make(DiskSpace::class)));
        $this->app->bind(SourceReleases::class, fn (): SourceReleases => new SourceReleases(config()->string('tracker.source_url'), config()->string('tracker.version')));
        $this->app->bind(DataVolume::class, fn (): DataVolume => DataVolume::of(SqliteFile::of(DB::connection())));
        $this->app->bind(ScheduledBackups::class, fn (): ScheduledBackups => new ScheduledBackups(SqliteFile::of(DB::connection()), $this->app->make(BackupDirectory::class), $this->app->make(Retention::class), $this->app->make(DiskSpace::class), $this->app->make(AccountBackups::class)));
        $this->app->bind(Retention::class, fn (): Retention => Retention::configured());
        $this->app->bind(BackupDirectory::class, fn (): BackupDirectory => BackupDirectory::configured(SqliteFile::of(DB::connection())?->path()));
        $this->callAfterResolving(AttentionRegistry::class, function (AttentionRegistry $attention): void {
            $attention->register('stalled-processes', StalledProcesses::class);
            $attention->register('problems-from-checks', ProblemsFromChecks::class);
            $attention->register('storage-setup', StorageSetup::class);
            $attention->register('low-disk-space', LowDiskSpace::class);
            $attention->register('recently-failed-jobs', RecentlyFailedJobs::class);
            $attention->register('app-url', LoopbackAppUrl::class);
            $attention->register('new-release', NewRelease::class);
        });
    }
}
