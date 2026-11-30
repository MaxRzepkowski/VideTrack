<?php

namespace App\Support\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * The SQLite database's backups, in one directory beside it: the snapshot a
 * start takes before it migrates, and the database a restore puts aside.
 */
final readonly class Backups
{
    /** Snapshots taken before migrating that are kept; older ones go. */
    public const KEPT_BEFORE_MIGRATING = 5;

    /**
     * Names the snapshot of an upgrade that has not finished. A start whose
     * migration fails is started again and again by the container's restart
     * policy; a snapshot on every round would copy a half-migrated database
     * and, a few rounds later, rotate the one taken before the upgrade out.
     */
    private const UNFINISHED_UPGRADE = 'unfinished-upgrade';

    public function __construct(private string $directory) {}

    /** The backups of the database in this file, in a directory beside it, on the same volume. */
    public static function beside(string $database): self
    {
        return new self(dirname($database).'/backups');
    }

    /** The snapshot an earlier start took before an upgrade that has not finished; none when every upgrade did. */
    public function unfinishedUpgrade(): ?string
    {
        $marker = $this->path(self::UNFINISHED_UPGRADE);

        if (! File::isFile($marker)) {
            return null;
        }

        $snapshot = $this->path(trim(File::get($marker)));

        return File::isFile($snapshot) ? $snapshot : null;
    }

    /**
     * A consistent snapshot of the database before its migrations run, kept as
     * the restore point until the upgrade finishes. `VACUUM INTO` reads the
     * database as one transaction, so a write in the log beside it is in or
     * out whole.
     *
     * @param  ?string  $version  the version that ran on the database last, which can run the snapshot again
     */
    public function snapshotBeforeMigrating(Connection $database, ?string $version): string
    {
        File::ensureDirectoryExists($this->directory);

        $label = $version === null ? '' : preg_replace('/[^A-Za-z0-9.-]+/', '-', $version).'-';
        $snapshot = $this->path('pre-migrate-'.$label.self::stamp().'.sqlite');

        $database->statement('VACUUM INTO ?', [$snapshot]);
        File::put($this->path(self::UNFINISHED_UPGRADE), basename($snapshot));
        $this->pruneSnapshots();

        return $snapshot;
    }

    /** The upgrade went through: the next one takes a snapshot of its own. */
    public function upgradeFinished(): void
    {
        File::delete($this->path(self::UNFINISHED_UPGRADE));
    }

    /**
     * Puts a backup in the database's place, with the instance stopped. The
     * database it replaces goes aside whole, its write-ahead log and index
     * included: left beside the restored file, SQLite would play the old
     * log into it. The restore is undone the same way, from the set-aside
     * copy.
     *
     * @param  string  $backup  a file in this directory, by name, or a path
     * @return ?string where the replaced database went; none when there was none
     *
     * @throws RestoreRefused
     */
    public function restore(string $backup, string $database): ?string
    {
        $source = File::isFile($backup) ? $backup : $this->path($backup);

        if (! File::isFile($source)) {
            throw new RestoreRefused("There is no backup {$backup}.");
        }

        // A move onto it would replace the database set aside by a restore a moment ago.
        if (File::exists($this->path('pre-restore-'.self::stamp().'.sqlite'))) {
            throw new RestoreRefused('A database was set aside in this second already; run the restore again.');
        }

        // Checked on a copy beside the database, which then takes its place in one rename.
        $incoming = "{$database}.restoring";
        File::delete(self::withLog($incoming));
        File::copy($source, $incoming);

        try {
            self::check($incoming);
        } catch (RestoreRefused $e) {
            File::delete(self::withLog($incoming));

            throw $e;
        }
        File::delete(array_slice(self::withLog($incoming), 1));

        $aside = null;

        if (File::isFile($database)) {
            File::ensureDirectoryExists($this->directory);
            $aside = $this->path('pre-restore-'.self::stamp().'.sqlite');

            foreach (self::withLog($database) as $index => $file) {
                if (File::exists($file)) {
                    File::move($file, self::withLog($aside)[$index]);
                }
            }
        }

        File::move($incoming, $database);
        // The snapshot an unfinished upgrade kept is not the restore point of the database restored now.
        $this->upgradeFinished();

        return $aside;
    }

    /** @throws RestoreRefused */
    private static function check(string $file): void
    {
        $name = 'backup-check';

        try {
            $connection = DB::connectUsing($name, ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => false], force: true);
            $verdict = $connection->scalar('PRAGMA integrity_check');
            $migrations = $connection->select("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'migrations'");
        } catch (QueryException) {
            throw new RestoreRefused('The backup cannot be read: it is damaged or not a SQLite database.');
        } finally {
            DB::purge($name);
        }

        // A sound database answers one row, "ok"; a damaged one a row per fault.
        if ($verdict !== 'ok') {
            throw new RestoreRefused('The backup is damaged: SQLite\'s integrity check fails.');
        }

        if ($migrations === []) {
            throw new RestoreRefused('The backup is not a VideTrack database.');
        }
    }

    /** When a backup was made, in its name: sorted by name, the backups of one kind are in time order. */
    private static function stamp(): string
    {
        return now()->format('Ymd-His');
    }

    /** @return array{string, string, string} the database file, its write-ahead log and the log's index */
    private static function withLog(string $file): array
    {
        return [$file, "{$file}-wal", "{$file}-shm"];
    }

    private function pruneSnapshots(): void
    {
        $snapshots = glob($this->path('pre-migrate-*.sqlite')) ?: [];
        usort($snapshots, fn (string $a, string $b): int => [filemtime($b), $b] <=> [filemtime($a), $a]);

        // An old snapshot that stays costs disk space, not data: the start goes on.
        File::delete(array_slice($snapshots, self::KEPT_BEFORE_MIGRATING));
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }
}
