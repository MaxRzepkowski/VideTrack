<?php

namespace Tests\Fakes;

use App\Support\DiskSpace;

/** A disk with as much room as the test says; the real disk's room when it says nothing. */
class FakeDiskSpace extends DiskSpace
{
    public static ?int $free = null;

    public function free(string $path): ?int
    {
        return self::$free ?? parent::free($path);
    }
}
