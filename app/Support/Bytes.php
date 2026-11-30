<?php

namespace App\Support;

/** Sizes as the instance's pages give them: whole megabytes. */
final class Bytes
{
    private const PER_MEGABYTE = 1024 * 1024;

    public static function megabytes(int $bytes): int
    {
        return (int) round($bytes / self::PER_MEGABYTE);
    }

    public static function fromMegabytes(int $megabytes): int
    {
        return $megabytes * self::PER_MEGABYTE;
    }
}
