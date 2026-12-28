<?php

namespace App\Console\Commands;

use App\Support\Database\BackupManifest;
use App\Support\Database\Backups;
use App\Support\Database\RestoreRefused;
use App\Support\Database\SqliteFile;
use App\Tasks\Backups\AfterRestore;
use App\Tasks\Backups\BackupDirectory;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Puts a backup in the SQLite database's place. Run with the instance
 * stopped (`docker compose run`): a running queue or web server keeps
 * writing to the database the restore sets aside.
 */
class BackupRestoreCommand extends Command
{
    protected $signature = 'vide:backup:restore
        {backup : A backup by name (beside the database, or among the nightly ones), or a path}
        {--database= : The connection whose database to restore; the default one when left out}';

    protected $description = 'Restore the database from a backup, with VideTrack stopped';

    public function handle(AfterRestore $after): int
    {
        $name = $this->option('database');
        $connection = is_string($name) ? $name : config()->string('database.default');
        $sqlite = SqliteFile::of(DB::connection($connection));

        if ($sqlite === null) {
            $this->error('Only a SQLite database file is restored here; restore another one with its own tools.');

            return self::FAILURE;
        }
        $file = $sqlite->path();
        $backups = Backups::beside($file);
        $backup = $this->find($backups, $this->argument('backup'), $file);

        try {
            $manifest = BackupManifest::of($backup);
            DB::purge($connection);
            $lines = [];
            $aside = $backups->restore($backup, $file, function (string $copy, ?string $previous) use ($after, &$lines): void {
                $lines = $this->settle($after, $copy, $previous);
            });
        } catch (RestoreRefused $e) {
            $this->error("Nothing was restored. {$e->reason()}");

            return self::FAILURE;
        }

        if ($manifest !== null) {
            $this->line("The backup was made at {$manifest->madeAt->toDateTimeString()} by VideTrack {$manifest->version}, with {$manifest->accounts} accounts.");
        }

        foreach ($lines as $line) {
            $this->line($line);
        }

        $this->info('The database is restored; start VideTrack again.');

        if ($aside !== null) {
            $this->line("The database it replaced is in {$aside}.");
        }

        return self::SUCCESS;
    }

    /** A backup by name is looked for beside the database first, then among the nightly ones. */
    private function find(Backups $beside, string $backup, string $database): string
    {
        $nightly = BackupDirectory::configured($database)->database()->directory."/{$backup}";

        return $beside->locate($backup) ?? (File::isFile($nightly) ? $nightly : $backup);
    }

    /** @return list<string> */
    private function settle(AfterRestore $after, string $copy, ?string $previous): array
    {
        $name = 'restore-copy';
        try {
            // Only the main file is installed. Keep all cleanup writes there.
            DB::connectUsing($name, ['driver' => 'sqlite', 'database' => $copy, 'journal_mode' => 'DELETE'], force: true);

            return $after->settle($name, $previous);
        } catch (QueryException) {
            throw new RestoreRefused('The backup could not be prepared for startup.');
        } finally {
            DB::purge($name);
        }
    }
}
