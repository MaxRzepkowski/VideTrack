<?php

use App\Support\DiskSpace;

test('the room a set of directories takes counts each file once, a link and a missing directory as nothing', function () {
    $data = scratchDirectory('data');
    mkdir("{$data}/backups");
    file_put_contents("{$data}/database.sqlite", str_repeat('a', 300));
    file_put_contents("{$data}/backups/nightly.sqlite", str_repeat('b', 200));
    $storage = scratchDirectory('storage');
    file_put_contents("{$storage}/avatar.png", str_repeat('c', 50));
    symlink("{$data}/database.sqlite", "{$storage}/linked.sqlite");

    expect((new DiskSpace)->used([$data, $storage]))->toBe(550)
        // The backups inside the data directory, named again: counted once.
        ->and((new DiskSpace)->used([$data, "{$data}/backups"]))->toBe(500)
        ->and((new DiskSpace)->used(["{$data}/backups", $data]))->toBe(500)
        ->and((new DiskSpace)->used([$data, "{$data}/missing"]))->toBe(500);
});
