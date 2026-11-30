<?php

namespace App\Support\Database;

/** How a SQLite file's space is taken, in bytes. */
final readonly class SqliteUsage
{
    public function __construct(
        public int $fileBytes,
        public int $unusedBytes,
        public int $logBytes,
    ) {}

    /** The bytes the database itself takes: what a compacted file would weigh. */
    public function usedBytes(): int
    {
        return max(0, $this->fileBytes - $this->unusedBytes);
    }

    /** The part of the file no row uses, from 0 to 1. */
    public function unusedShare(): float
    {
        return $this->fileBytes === 0 ? 0.0 : $this->unusedBytes / $this->fileBytes;
    }
}
