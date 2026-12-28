<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Scratch files a test writes outside the app (an upload, a CSV, a lang tree):
 * made through these helpers, they are gone when the test ends.
 */

/** @return list<string> */
function &scratchPaths(): array
{
    static $paths = [];

    return $paths;
}

/** A fresh path in the system's temp directory, removed after the test. */
function scratchPath(string $prefix, string $suffix = ''): string
{
    $path = (string) tempnam(sys_get_temp_dir(), $prefix);
    $paths = &scratchPaths();
    $paths[] = $path;

    if ($suffix !== '') {
        $paths[] = $path .= $suffix;
    }

    return $path;
}

/**
 * A database file migrated to today's schema, reachable as the `scratch`
 * connection; it and the journal files WAL keeps beside it go after the test.
 */
function migratedScratchDatabase(string $prefix): void
{
    $file = scratchPath($prefix, '.sqlite');
    $paths = &scratchPaths();
    array_push($paths, "{$file}-wal", "{$file}-shm");

    config(['database.connections.scratch' => [...config()->array('database.connections.sqlite'), 'database' => $file]]);
    expect(Artisan::call('migrate', ['--database' => 'scratch', '--force' => true]))->toBe(0);
}

/** A separate SQLite file with the same tables, indexes and migration history as the test database. */
function copyTestSchema(ConnectionInterface $target): void
{
    $schema = DB::table('sqlite_master')
        ->whereNotNull('sql')
        ->where('name', 'not like', 'sqlite_%')
        ->orderByRaw("type = 'table' desc")
        ->pluck('sql');
    $migrations = DB::table('migrations')->get()->map(fn (object $row) => (array) $row);

    $target->transaction(function () use ($schema, $target, $migrations) {
        foreach ($schema as $sql) {
            $target->statement($sql);
        }

        $target->table('migrations')->insert($migrations->all());
    });
}

/** A path in the system's temp directory that nothing has made yet; whatever the test makes there goes after it. */
function scratchLocation(string $prefix): string
{
    $path = sys_get_temp_dir().'/'.$prefix.uniqid();
    $paths = &scratchPaths();
    $paths[] = $path;

    return $path;
}

/** A fresh directory in the system's temp directory, removed after the test. */
function scratchDirectory(string $prefix): string
{
    $path = sys_get_temp_dir().'/'.$prefix.uniqid();
    mkdir($path, 0777, true);
    $paths = &scratchPaths();
    $paths[] = $path;

    return $path;
}

function removeScratch(): void
{
    $paths = &scratchPaths();

    foreach ($paths as $path) {
        if (is_dir($path)) {
            exec('rm -rf '.escapeshellarg($path));
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    $paths = [];
}
