<?php

namespace App\Support\Database;

use ErrorException;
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

    /** Where a backup given by its path, or by its name in this directory, lies; none when it is not there. */
    public function locate(string $backup): ?string
    {
        foreach ([$backup, $this->path($backup)] as $path) {
            if (File::isFile($path)) {
                return $path;
            }
        }

        return null;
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
     * A compressed backup (`.gz`) is unpacked on the way; one with a manifest
     * beside it is first checked against the checksum the manifest keeps.
     *
     * @param  string  $backup  a file in this directory, by name, or a path
     * @return ?string where the replaced database went; none when there was none
     *
     * @throws RestoreRefused
     */
    public function restore(string $backup, string $database): ?string
    {
        $source = $this->locate($backup) ?? throw new RestoreRefused("There is no backup {$backup}.");

        // A move onto it would replace the database set aside by a restore a moment ago.
        if (File::exists($this->path('pre-restore-'.self::stamp().'.sqlite'))) {
            throw new RestoreRefused('A database was set aside in this second already; run the restore again.');
        }

        $manifest = BackupManifest::of($source);

        if ($manifest !== null && ! $manifest->matches($source)) {
            throw new RestoreRefused('The backup is damaged: it does not match the checksum in its manifest.');
        }

        // Checked on a copy beside the database, which then takes its place in one rename.
        $incoming = "{$database}.restoring";
        File::delete(self::withLog($incoming));

        try {
            self::bringIn($source, $incoming);
            self::verify($incoming);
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

    /**
     * Whether a file is a sound VideTrack database: one SQLite reads, finds no
     * fault in and that holds the migrations a start brings up to date.
     *
     * @throws RestoreRefused
     */
    public static function verify(string $file): void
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

    /**
     * The backup as a plain database file at $to: a compressed one unpacked.
     *
     * @throws RestoreRefused
     */
    private static function bringIn(string $backup, string $to): void
    {
        if (! str_ends_with($backup, '.gz')) {
            File::copy($backup, $to);

            return;
        }

        // A damaged stream ends early rather than failing: the check that follows tells.
        try {
            self::stream("compress.zlib://{$backup}", $to);
        } catch (BackupFailed) {
            throw new RestoreRefused('The backup cannot be unpacked.');
        }
    }

    /**
     * Compresses $raw into $packed and reads the result back: a gzip stream
     * cut short still reads as far as it goes, so only one that unpacks to the
     * very bytes it was made from is whole. Answers the packed file's SHA-256.
     *
     * @throws BackupFailed
     */
    public static function compressChecked(string $raw, string $packed): string
    {
        self::stream($raw, "compress.zlib://{$packed}");

        if (self::sha256($raw) !== self::sha256("compress.zlib://{$packed}")) {
            throw new BackupFailed('A compressed backup does not unpack to what it was made from.');
        }

        return self::sha256($packed);
    }

    /**
     * Copies a file a piece at a time, either side through a stream wrapper
     * (`compress.zlib://` packs or unpacks on the way), so a large database
     * never sits in memory whole.
     *
     * @throws BackupFailed
     */
    public static function stream(string $from, string $to): void
    {
        try {
            self::copyStream($from, $to);
        } catch (ErrorException $e) {
            // Laravel turns what PHP warns about (a file it cannot open, a full disk) into this.
            throw new BackupFailed('A backup could not be copied.', previous: $e);
        }
    }

    /**
     * @throws BackupFailed|ErrorException
     */
    private static function copyStream(string $from, string $to): void
    {
        $in = $out = false;

        try {
            $in = fopen($from, 'rb');
            $out = fopen($to, 'wb');

            if ($in === false || $out === false || stream_copy_to_stream($in, $out) === false) {
                throw new BackupFailed('A backup could not be copied.');
            }

            // Closing a compressing stream writes the end of the gzip stream: a close that fails leaves it cut short.
            if (! fclose($out)) {
                throw new BackupFailed('A backup could not be written whole.');
            }
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }

            if (is_resource($out)) {
                fclose($out);
            }
        }
    }

    /** @throws BackupFailed */
    private static function sha256(string $file): string
    {
        try {
            return hash_file('sha256', $file) ?: throw new BackupFailed('A backup could not be read back.');
        } catch (ErrorException $e) {
            throw new BackupFailed('A backup could not be read back.', previous: $e);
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
