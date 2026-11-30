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

    /** Free space on the disk that holds the file; none when the system will not say. */
    public function diskFreeBytes(): ?int
    {
        $free = disk_free_space(dirname($this->path));

        return $free === false ? null : (int) $free;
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
