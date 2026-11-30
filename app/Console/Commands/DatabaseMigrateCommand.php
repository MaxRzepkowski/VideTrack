<?php

namespace App\Console\Commands;

use App\Support\Database\Backups;
use App\Support\QueryRow;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;

/**
 * Brings the database to the schema of this build, the way every start of
 * the container does: a database a newer build migrated stops the start, a
 * SQLite database with migrations to run is backed up first, and the version
 * that brought it up to date is written down.
 */
class DatabaseMigrateCommand extends Command
{
    protected $signature = 'vide:database:migrate
        {--database= : The connection to migrate; the default one when left out}';

    protected $description = 'Back up the database when it has migrations to run, then run them';

    private const VERSIONS = 'app_versions';

    public function handle(Migrator $migrator): int
    {
        $name = $this->option('database');
        $name = is_string($name) ? $name : DB::getDefaultConnection();
        $database = DB::connection($name);

        $ran = $migrator->usingConnection($name, fn (): array => $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : []);
        $known = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));

        // A database moves forward only: this build cannot know what a newer one changed, so it does not start on it.
        $unknown = array_values(array_diff($ran, $known));

        if ($unknown !== []) {
            $newer = $this->lastVersion($database);
            $this->error('This database was brought up to date by a newer VideTrack'.($newer === null ? '' : " ({$newer})")
                .', which ran migrations this one does not have. Start that version or a newer one, or restore the backup taken'
                .' before the upgrade: docs/upgrading.md, "Going back".');
            $this->line('Unknown migrations: '.implode(', ', $unknown));

            return self::FAILURE;
        }

        $file = $database->getDriverName() === 'sqlite' ? $database->getConfig('database') : null;
        $backups = is_string($file) ? Backups::beside($file) : null;

        // A fresh database has nothing to lose.
        if ($backups !== null && $ran !== [] && array_diff($known, $ran) !== []) {
            $this->backUp($backups, $database);
        }

        $migrated = $this->call('migrate', ['--force' => true, '--database' => $name]);

        if ($migrated !== self::SUCCESS) {
            return $migrated;
        }

        $backups?->upgradeFinished();
        $database->table(self::VERSIONS)->upsert(
            ['version' => config()->string('tracker.version'), 'last_started_at' => now()],
            ['version'],
            ['last_started_at'],
        );

        return self::SUCCESS;
    }

    private function backUp(Backups $backups, Connection $database): void
    {
        $earlier = $backups->unfinishedUpgrade();

        if ($earlier !== null) {
            $this->warn("An earlier upgrade did not finish; its restore point stays {$earlier}.");

            return;
        }

        $snapshot = $backups->snapshotBeforeMigrating($database, $this->lastVersion($database));
        $this->info("Backed up the database to {$snapshot}.");
    }

    /** The version that started on the database last; none before the first one that wrote it down. */
    private function lastVersion(Connection $database): ?string
    {
        if (! $database->getSchemaBuilder()->hasTable(self::VERSIONS)) {
            return null;
        }

        $row = $database->table(self::VERSIONS)->orderByDesc('last_started_at')->first(['version']);

        return $row === null ? null : QueryRow::text($row, 'version');
    }
}
