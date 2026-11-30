<?php

namespace App\Console\Commands;

use App\Support\Database\Backups;
use App\Support\Database\RestoreRefused;
use App\Support\Database\SqliteFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts a backup in the SQLite database's place. Run with the instance
 * stopped (`docker compose run`): a running queue or web server keeps
 * writing to the database the restore sets aside.
 */
class BackupRestoreCommand extends Command
{
    protected $signature = 'vide:backup:restore
        {backup : A file in the backups directory beside the database, by name, or a path}
        {--database= : The connection whose database to restore; the default one when left out}';

    protected $description = 'Restore the database from a backup, with VideTrack stopped';

    public function handle(): int
    {
        $name = $this->option('database');
        $database = DB::connection(is_string($name) ? $name : null);
        $sqlite = SqliteFile::of($database);

        if ($sqlite === null) {
            $this->error('Only a SQLite database file is restored here; restore another one with its own tools.');

            return self::FAILURE;
        }
        $file = $sqlite->path();

        try {
            $aside = Backups::beside($file)->restore($this->argument('backup'), $file);
        } catch (RestoreRefused $e) {
            $this->error("Nothing was restored. {$e->reason()}");

            return self::FAILURE;
        }

        $this->info('The database is restored; start VideTrack again.');

        if ($aside !== null) {
            $this->line("The database it replaced is in {$aside}.");
        }

        return self::SUCCESS;
    }
}
