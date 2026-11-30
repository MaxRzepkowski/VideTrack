<?php

namespace App\Support\Database;

use App\Support\Numbers;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\File;
use UnexpectedValueException;

/**
 * The file a SQLite connection keeps its database in: how much of it is in
 * use, and the upkeep SQLite leaves to its user. Deleted rows free their
 * pages inside the file, which never gets shorter on its own.
 */
final readonly class SqliteFile
{
    /**
     * Statistics for every table, not only those this fresh connection queried (0x10000), analyzed where they would
     * help (0x02). Public for a database in memory too, which has no file but a query planner all the same.
     */
    public const OPTIMIZE_EVERY_TABLE = 'PRAGMA optimize=0x10002';

    /** A copy of the database holds every account's data: only the instance's own user reads it. */
    public const OWNER_ONLY = 0600;

    private function __construct(private Connection $database, private string $path) {}

    /** The file behind the connection; none for another engine or a database in memory. */
    public static function of(Connection $database): ?self
    {
        $path = $database->getConfig('database');

        if ($database->getDriverName() !== 'sqlite' || ! is_string($path) || $path === ':memory:' || str_contains($path, 'mode=memory')) {
            return null;
        }

        return new self($database, $path);
    }

    public function usage(): SqliteUsage
    {
        clearstatcache();
        $wal = "{$this->path}-wal";

        return new SqliteUsage(
            fileBytes: File::size($this->path),
            unusedBytes: $this->pragma('freelist_count') * $this->pragma('page_size'),
            logBytes: File::isFile($wal) ? File::size($wal) : 0,
        );
    }

    /** Where the file lies. */
    public function path(): string
    {
        return $this->path;
    }

    private function pragma(string $name): int
    {
        return Numbers::int($this->database->scalar("PRAGMA {$name}"))
            ?? throw new UnexpectedValueException("SQLite answered PRAGMA {$name} with no number.");
    }

    public function optimize(): void
    {
        $this->database->statement(self::OPTIMIZE_EVERY_TABLE);
    }

    /**
     * A compressed copy of the database, put under its name whole or not at
     * all: read as one transaction (`VACUUM INTO`, so a write in the log is in
     * or out whole), checked by SQLite before it is compressed, read back
     * after, and readable by the instance's user alone. Answers the SHA-256 of
     * the compressed file.
     *
     * @throws BackupFailed
     */
    public function compressedCopy(string $target): string
    {
        $raw = "{$target}.sqlite.part";
        $packed = "{$target}.part";

        try {
            File::delete([$raw, $packed]);
            $this->database->statement('VACUUM INTO ?', [$raw]);
            self::sound($raw);
            Backups::stream($raw, "compress.zlib://{$packed}");

            // A gzip stream cut short still reads as far as it goes: only the whole of it unpacks to the same bytes.
            if (self::sha256($raw) !== self::sha256("compress.zlib://{$packed}")) {
                throw new BackupFailed('The compressed copy does not unpack to the database it was made from.');
            }

            chmod($packed, self::OWNER_ONLY);
            $sha256 = self::sha256($packed);
            File::move($packed, $target);

            return $sha256;
        } finally {
            File::delete([$raw, $packed]);
        }
    }

    /** The connection the file belongs to. */
    public function connection(): Connection
    {
        return $this->database;
    }

    /** @throws BackupFailed */
    private static function sound(string $copy): void
    {
        try {
            Backups::verify($copy);
        } catch (RestoreRefused $e) {
            throw new BackupFailed("The copy of the database is not sound: {$e->reason()}");
        }
    }

    /** @throws BackupFailed */
    private static function sha256(string $file): string
    {
        return hash_file('sha256', $file) ?: throw new BackupFailed('A copy of the database could not be read back.');
    }

    /**
     * Writes the database anew without its unused pages. It holds the whole
     * file for writing while it works. In WAL mode the new pages go through
     * the log, so the log is emptied and cut back afterwards; a reader still
     * at it leaves that to the next checkpoint.
     */
    public function compact(): void
    {
        $this->database->statement('VACUUM');
        $this->database->select('PRAGMA wal_checkpoint(TRUNCATE)');
    }
}
