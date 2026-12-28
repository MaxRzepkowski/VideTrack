<?php

namespace App\Support\Database;

use App\Support\QueryRow;
use ErrorException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\File;
use stdClass;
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
        // Pages in the write-ahead log count towards a compacted copy even
        // before a checkpoint grows the main file. Read all three in one snapshot.
        $pages = $this->database->selectOne('SELECT page_count, freelist_count, page_size FROM pragma_page_count(), pragma_freelist_count(), pragma_page_size()');
        if (! $pages instanceof stdClass) {
            throw new UnexpectedValueException('SQLite returned no page counts.');
        }

        $size = QueryRow::int($pages, 'page_size');
        clearstatcache();
        $wal = "{$this->path}-wal";

        return new SqliteUsage(
            fileBytes: File::size($this->path),
            logicalBytes: QueryRow::int($pages, 'page_count') * $size,
            unusedBytes: QueryRow::int($pages, 'freelist_count') * $size,
            logBytes: File::isFile($wal) ? File::size($wal) : 0,
        );
    }

    /** Where the file lies. */
    public function path(): string
    {
        return $this->path;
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
            $sha256 = Backups::compressChecked($raw, $packed);
            chmod($packed, self::OWNER_ONLY);
            File::move($packed, $target);

            return $sha256;
        } catch (QueryException|ErrorException $e) {
            // A full disk or a directory that turned read-only, told by SQLite or by PHP.
            throw new BackupFailed('A copy of the database could not be written.', previous: $e);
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
