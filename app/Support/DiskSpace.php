<?php

namespace App\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The room on the disk the instance's files live on: how much is left, as the
 * system tells it, and how much the instance's own directories take of it.
 * Not final: a test stands in for a disk nearly full, or for directories
 * whose size it chooses.
 */
class DiskSpace
{
    /** Free bytes on the disk that holds $path; none when the system will not say. */
    public function free(string $path): ?int
    {
        $free = is_dir($path) || is_file($path) ? disk_free_space($path) : false;

        return $free === false ? null : (int) $free;
    }

    /**
     * The bytes the files under the directories take, each file counted once
     * though one directory lies inside another. A directory that is missing
     * or will not be read, and a file gone while it is counted, count as
     * nothing.
     *
     * @param  list<string>  $directories
     */
    public function used(array $directories): int
    {
        $bytes = 0;

        foreach ($this->outermost($directories) as $directory) {
            // One file at a time: a listing of a large cache would not fit the worker's memory.
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );

            foreach ($files as $file) {
                if (! $file instanceof SplFileInfo || $file->isLink() || ! $file->isFile()) {
                    continue;
                }

                try {
                    $bytes += $file->getSize();
                } catch (RuntimeException) {
                    continue;
                }
            }
        }

        return $bytes;
    }

    /**
     * The directories that exist, less any inside another of them.
     *
     * @param  list<string>  $directories
     * @return list<string>
     */
    private function outermost(array $directories): array
    {
        $real = array_values(array_unique(array_filter(array_map(
            fn (string $directory): string|false => is_dir($directory) ? realpath($directory) : false,
            $directories,
        ))));

        return array_values(array_filter($real, fn (string $directory): bool => array_filter(
            $real,
            fn (string $other): bool => $other !== $directory && str_starts_with($directory.DIRECTORY_SEPARATOR, $other.DIRECTORY_SEPARATOR),
        ) === []));
    }
}
