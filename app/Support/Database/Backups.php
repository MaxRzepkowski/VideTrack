<?php

namespace App\Support\Database;

use App\Support\Numbers;
use App\Support\QueryRow;
use Closure;
use ErrorException;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use stdClass;

/**
 * The SQLite database's backups, in one directory beside it: the snapshot a
 * start takes before it migrates, and the database a restore puts aside.
 */
final readonly class Backups
{
    /** Snapshots taken before migrating that are kept; older ones go. */
    public const KEPT_BEFORE_MIGRATING = 5;

    private const WAL_HEADER_BYTES = 32;

    private const FRAME_HEADER_BYTES = 24;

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

        UpgradeSnapshot::write($database, $snapshot, $this->path(self::UNFINISHED_UPGRADE));
        $this->pruneSnapshots($snapshot);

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
     * @param  (Closure(string, ?string): void)|null  $prepare  finish the checked copy before moving the original
     * @return ?string where the replaced database went; none when there was none
     *
     * @throws RestoreRefused
     */
    public function restore(string $backup, string $database, ?Closure $prepare = null): ?string
    {
        $source = $this->locate($backup) ?? throw new RestoreRefused("There is no backup {$backup}.");

        $aside = $this->path('pre-restore-'.self::stamp().'.sqlite');
        foreach (self::withLog($aside) as $path) {
            if (File::exists($path)) {
                throw new RestoreRefused('A database was set aside in this second already; run the restore again.');
            }
        }

        $manifest = BackupManifest::of($source);
        if ($manifest !== null && ! $manifest->matches($source)) {
            throw new RestoreRefused('The backup is damaged: it does not match the checksum in its manifest.');
        }

        // A private directory on the target volume isolates the source log
        // from the live one and lets SQLite rebuild its own shared-memory index.
        $work = "{$database}.restoring-".Str::uuid();
        $incoming = "{$work}/incoming.sqlite";
        try {
            if (! File::makeDirectory($work, 0700)) {
                throw new RestoreRefused('Cannot create a working directory for the restore.');
            }

            try {
                self::bringIn($source, $incoming);
                chmod($incoming, SqliteFile::OWNER_ONLY);
                self::verify($incoming);
                File::ensureDirectoryExists($this->directory);
                // Reading the old database can checkpoint its log. Finish
                // those reads before deciding which files to move together.
                if ($prepare !== null) {
                    $prepare($incoming, File::isFile($database) ? $database : null);
                }

                $replaced = self::replace($database, $incoming, $aside);
            } finally {
                File::deleteDirectory($work);
            }
        } catch (ErrorException|BackupFailed) {
            throw new RestoreRefused('The backup could not be prepared for restore.');
        }

        // The snapshot an unfinished upgrade kept is not the restore point of the database restored now.
        $this->upgradeFinished();

        return $replaced;
    }

    /** Put every file back if any move fails, even the final rename. */
    private static function replace(string $database, string $incoming, string $aside): ?string
    {
        $targets = self::withLog($aside);
        $moved = [];
        $installed = false;
        try {
            foreach (self::withLog($database) as $index => $file) {
                if (! File::exists($file)) {
                    continue;
                }

                if (! File::isFile($file) || ($index > 0 && $moved === [])) {
                    throw new RestoreRefused('The destination has an incomplete database or journal.');
                }

                $target = $targets[$index];
                self::move($file, $target);
                $moved[$target] = $file;
            }

            self::move($incoming, $database);
            $installed = true;
        } finally {
            if (! $installed) {
                foreach (array_reverse($moved) as $target => $file) {
                    self::move($target, $file);
                }
            }
        }

        return $moved === [] ? null : $aside;
    }

    private static function move(string $from, string $to): void
    {
        if (! File::move($from, $to)) {
            throw new RestoreRefused("Could not move {$from} to {$to}.");
        }
    }

    /**
     * Whether a file is a sound VideTrack database: one SQLite reads, finds no
     * fault in and that holds its catalog and history. Only call this on
     * a private copy: the check folds committed writes into the main file.
     *
     * @throws RestoreRefused
     */
    public static function verify(string $file): void
    {
        $name = 'backup-check';
        $tables = ['migrations', 'media_items', 'plays'];
        $migrations = ['2026_11_15_000001_create_catalog_tables', '2026_11_15_000002_create_library_history_tables'];

        try {
            $connection = DB::connectUsing($name, ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => false], force: true);
            $logBytes = File::isFile("{$file}-wal") ? File::size("{$file}-wal") : 0;
            if ($logBytes > 0) {
                self::checkpoint($connection, $logBytes);
            }

            if ($connection->scalar('PRAGMA integrity_check') !== 'ok') {
                throw new RestoreRefused('The backup is damaged: SQLite\'s integrity check fails.');
            }

            // The migrations table alone is shared by unrelated Laravel applications.
            if ($connection->table('sqlite_master')->where('type', 'table')->whereIn('name', $tables)->count() !== count($tables)
                || $connection->table('migrations')->whereIn('migration', $migrations)->distinct()->count('migration') !== count($migrations)) {
                throw new RestoreRefused('The backup is not a VideTrack database.');
            }
        } catch (QueryException) {
            throw new RestoreRefused('The backup cannot be read: it is damaged or not a SQLite database.');
        } finally {
            DB::purge($name);
        }
    }

    /** Only the main file is installed. Every committed frame must reach it before that move. */
    private static function checkpoint(ConnectionInterface $connection, int $logBytes): void
    {
        // SQLite ignores a partial last frame. Check alignment only, since
        // a reset may leave whole frames from the previous log at the end.
        $frameBytes = self::FRAME_HEADER_BYTES + Numbers::intOrFail($connection->scalar('PRAGMA page_size'));
        if (($logBytes - self::WAL_HEADER_BYTES) % $frameBytes !== 0) {
            throw new RestoreRefused('The backup write-ahead log is incomplete.');
        }

        $result = $connection->selectOne('PRAGMA wal_checkpoint(FULL)');
        if (! $result instanceof stdClass || QueryRow::int($result, 'busy') !== 0
            || QueryRow::int($result, 'log') <= 0 || QueryRow::int($result, 'log') !== QueryRow::int($result, 'checkpointed')) {
            throw new RestoreRefused('The backup write-ahead log could not be applied.');
        }
    }

    private static function bringIn(string $backup, string $to): void
    {
        if (str_ends_with($backup, '.gz')) {
            self::stream("compress.zlib://{$backup}", $to);

            // The gzip wrapper can return every database page even if the
            // stream ended before its CRC and uncompressed length were written.
            $crc = hash_file('crc32b', $to, true);
            $footer = file_get_contents($backup, offset: -8);
            if ($crc === false || $footer !== strrev($crc).pack('V', File::size($to))) {
                throw new RestoreRefused('The compressed backup is incomplete or damaged.');
            }

            return;
        }

        self::stream($backup, $to);
        if (File::exists("{$backup}-wal")) {
            self::stream("{$backup}-wal", "{$to}-wal");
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

    private function pruneSnapshots(string $current): void
    {
        // Never rotate out the current restore point, even if the clock moved back.
        // Older builds could leave an empty destination after a failed VACUUM.
        $snapshots = array_filter(
            glob($this->path('pre-migrate-*.sqlite')) ?: [],
            static fn (string $file): bool => $file !== $current && File::isFile($file) && File::size($file) > 0,
        );
        usort($snapshots, fn (string $a, string $b): int => [filemtime($b), $b] <=> [filemtime($a), $a]);

        // An old snapshot that stays costs disk space, not data: the start goes on.
        File::delete(array_slice($snapshots, self::KEPT_BEFORE_MIGRATING - 1));
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }
}
