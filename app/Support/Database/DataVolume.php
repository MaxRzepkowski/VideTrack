<?php

namespace App\Support\Database;

/**
 * Where the instance keeps its data: the directory of its SQLite file, or the
 * storage for another database engine. The disk it lies on is the one whose
 * room the instance page reports and warns about.
 */
final readonly class DataVolume
{
    public function __construct(public string $path) {}

    public static function of(?SqliteFile $file): self
    {
        return new self($file === null ? storage_path() : dirname($file->path()));
    }
}
