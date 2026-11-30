<?php

namespace App\Support\Database;

use RuntimeException;

/** A restore that would lose data or cannot work: the backup is missing, damaged or not VideTrack's. */
final class RestoreRefused extends RuntimeException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct($reason);
    }

    /** What the operator reads. */
    public function reason(): string
    {
        return $this->reason;
    }
}
