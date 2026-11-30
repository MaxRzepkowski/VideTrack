<?php

use App\Support\Database\Backups;
use App\Support\Database\RestoreRefused;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->volume = scratchDirectory('volume');
    $this->database = "{$this->volume}/database.sqlite";
    $this->backups = Backups::beside($this->database);
    File::ensureDirectoryExists("{$this->volume}/backups");
});

/** A SQLite file holding a VideTrack schema's mark of which copy it is. */
function databaseFile(string $path, string $mark, bool $migrated = true): void
{
    touch($path);
    $connection = DB::connectUsing('scratch-file', ['driver' => 'sqlite', 'database' => $path], force: true);
    $connection->statement('CREATE TABLE marks (mark TEXT)');
    $connection->insert('INSERT INTO marks (mark) VALUES (?)', [$mark]);

    if ($migrated) {
        $connection->statement('CREATE TABLE migrations (migration TEXT, batch INTEGER)');
    }
    DB::purge('scratch-file');
}

function markOf(string $path): mixed
{
    $mark = DB::connectUsing('scratch-file', ['driver' => 'sqlite', 'database' => $path], force: true)
        ->scalar('SELECT mark FROM marks');
    DB::purge('scratch-file');

    return $mark;
}

test('a backup takes the database\'s place, and the database it replaced goes aside with its log', function () {
    databaseFile($this->database, 'today');
    File::put("{$this->database}-wal", 'the log of today');
    File::put("{$this->database}-shm", 'the index of that log');
    databaseFile("{$this->volume}/backups/yesterday.sqlite", 'yesterday');

    $aside = $this->backups->restore('yesterday.sqlite', $this->database);

    expect(markOf($this->database))->toBe('yesterday')
        ->and(File::exists("{$this->database}-wal"))->toBeFalse()
        ->and(File::exists("{$this->database}-shm"))->toBeFalse()
        ->and(File::exists("{$this->database}.restoring"))->toBeFalse()
        ->and($aside)->toBe("{$this->volume}/backups/pre-restore-20261010-120000.sqlite")
        ->and(File::get("{$aside}-wal"))->toBe('the log of today')
        ->and(File::get("{$aside}-shm"))->toBe('the index of that log')
        ->and(markOf((string) $aside))->toBe('today');
});

test('a backup is found by its path too, and restores where no database is left', function () {
    databaseFile($backup = scratchPath('backup'), 'yesterday');

    expect($this->backups->restore($backup, $this->database))->toBeNull()
        ->and(markOf($this->database))->toBe('yesterday');
});

test('a backup that cannot take the database\'s place leaves the database as it was', function (Closure $backup, string $reason) {
    databaseFile($this->database, 'today');
    $backup("{$this->volume}/backups/broken.sqlite");

    expect(fn () => $this->backups->restore('broken.sqlite', $this->database))->toThrow(RestoreRefused::class, $reason)
        ->and(markOf($this->database))->toBe('today')
        ->and(File::glob("{$this->volume}/*"))->toEqualCanonicalizing([$this->database, "{$this->volume}/backups"])
        ->and(File::glob("{$this->volume}/backups/pre-restore-*"))->toBe([]);
})->with([
    'not a database' => [fn (string $path) => File::put($path, 'a page of notes'), 'damaged or not a SQLite database'],
    'damaged' => [function (string $path) {
        databaseFile($path, 'yesterday');
        $connection = DB::connectUsing('scratch-file', ['driver' => 'sqlite', 'database' => $path], force: true);
        $connection->statement('CREATE TABLE rows (value TEXT)');
        $connection->statement("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 500) INSERT INTO rows SELECT 'row ' || i FROM n");
        $connection->statement('CREATE INDEX rows_value ON rows (value)');
        DB::purge('scratch-file');
        // A row the table holds changed under its index, which comes after it in the file.
        $bytes = File::get($path);
        File::put($path, substr_replace($bytes, 'ROW 250', (int) strpos($bytes, 'row 250'), 7));
    }, 'integrity check fails'],
    'another application\'s' => [fn (string $path) => databaseFile($path, 'yesterday', migrated: false), 'not a VideTrack database'],
]);

test('a restore does not set its database aside onto one set aside a moment ago', function () {
    databaseFile($this->database, 'today');
    databaseFile("{$this->volume}/backups/yesterday.sqlite", 'yesterday');
    $this->backups->restore('yesterday.sqlite', $this->database);

    expect(fn () => $this->backups->restore('yesterday.sqlite', $this->database))->toThrow(RestoreRefused::class, 'set aside in this second')
        ->and(markOf("{$this->volume}/backups/pre-restore-20261010-120000.sqlite"))->toBe('today');
});

test('a backup that is not there is refused', function () {
    expect(fn () => $this->backups->restore('missing.sqlite', $this->database))
        ->toThrow(RestoreRefused::class, 'There is no backup missing.sqlite.');
});

test('a restore ends an unfinished upgrade: the next one takes a backup of its own', function () {
    databaseFile($this->database, 'today');
    $snapshot = $this->backups->snapshotBeforeMigrating(DB::connectUsing('scratch-file', ['driver' => 'sqlite', 'database' => $this->database], force: true), '0.6.0');
    DB::purge('scratch-file');

    $this->backups->restore(basename($snapshot), $this->database);

    expect($this->backups->unfinishedUpgrade())->toBeNull();
});

test('the command says what it restored and where the replaced database went', function () {
    databaseFile($this->database, 'today');
    databaseFile("{$this->volume}/backups/yesterday.sqlite", 'yesterday');
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);

    $this->artisan('vide:backup:restore', ['backup' => 'yesterday.sqlite', '--database' => 'instance'])
        ->expectsOutput('The database is restored; start VideTrack again.')
        ->expectsOutput("The database it replaced is in {$this->volume}/backups/pre-restore-20261010-120000.sqlite.")
        ->assertSuccessful();

    expect(markOf($this->database))->toBe('yesterday');
});

test('the command restores nothing from a backup it cannot use', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);

    $this->artisan('vide:backup:restore', ['backup' => 'missing.sqlite', '--database' => 'instance'])
        ->expectsOutput('Nothing was restored. There is no backup missing.sqlite.')
        ->assertExitCode(Command::FAILURE);
});
