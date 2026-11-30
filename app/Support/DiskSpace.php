<?php

namespace App\Support;

/**
 * How much room is left on the disk under a path, as the system tells it.
 * Not final: a test stands in for a disk that is nearly full.
 */
class DiskSpace
{
    /** Free bytes on the disk that holds $path; none when the system will not say. */
    public function free(string $path): ?int
    {
        $free = is_dir($path) || is_file($path) ? disk_free_space($path) : false;

        return $free === false ? null : (int) $free;
    }
}
