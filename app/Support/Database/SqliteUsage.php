<?php

namespace App\Support\Database;

/** How a SQLite file's space is taken, in bytes. */
final readonly class SqliteUsage
{
    public function __construct(
        public int $fileBytes,
        public int $logicalBytes,
        public int $unusedBytes,
        public int $logBytes,
    ) {}

    /** The bytes the database itself takes: what a compacted file would weigh. */
    public function usedBytes(): int
    {
        return max(0, $this->logicalBytes - $this->unusedBytes);
    }

    /** The share of database pages on the freelist, from 0 to 1. */
    public function unusedShare(): float
    {
        return $this->logicalBytes === 0 ? 0.0 : $this->unusedBytes / $this->logicalBytes;
    }
}
