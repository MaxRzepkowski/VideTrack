<?php

namespace Tests\Fakes;

use App\Support\DiskSpace;

/** A disk with as much room, and directories taking as much of it, as the test says; the real disk's when it says nothing. */
class FakeDiskSpace extends DiskSpace
{
    public static ?int $free = null;

    public static ?int $used = null;

    public function free(string $path): ?int
    {
        return self::$free ?? parent::free($path);
    }

    public function used(array $directories): int
    {
        return self::$used ?? parent::used($directories);
    }
}
