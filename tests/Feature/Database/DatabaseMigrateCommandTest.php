<?php

use App\Support\Database\BackupFailed;
use App\Support\Database\Backups;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

// A database of its own, on a file: the test database runs inside a transaction, where SQLite takes no snapshot.
beforeEach(function () {
    $volume = scratchDirectory('volume');
    touch("{$volume}/database.sqlite");
    config(['database.connections.instance' => [
        'driver' => 'sqlite',
        'database' => "{$volume}/database.sqlite",
        'foreign_key_constraints' => true,
    ]]);
    $this->backups = "{$volume}/backups";
});

/** Runs the start's migration on the test's own database. */
function migrateInstance(string $version): int
{
    config(['tracker.version' => $version]);

    return Artisan::call('vide:database:migrate', ['--database' => 'instance']);
}

/** A migration of a later build, in a directory the migrator reads too; the file's path. */
function laterMigration(string $name, string $up): string
{
    $directory = scratchDirectory('migrations');
    File::put("{$directory}/{$name}.php", <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                {$up}
            }
        };
        PHP);
    app(Migrator::class)->path($directory);

    return "{$directory}/{$name}.php";
}

/** @return list<string> */
function snapshotsIn(string $directory): array
{
    return array_map(basename(...), glob("{$directory}/pre-migrate-*.sqlite") ?: []);
}

test('a fresh database is migrated without a backup, and the version is written down', function () {
    expect(migrateInstance('0.6.0'))->toBe(Command::SUCCESS)
        ->and(snapshotsIn($this->backups))->toBe([])
        ->and(DB::connection('instance')->table('app_versions')->pluck('version')->all())->toBe(['0.6.0']);
});

test('a start with nothing to migrate takes no backup', function () {
    migrateInstance('0.6.0');

    expect(migrateInstance('0.6.0'))->toBe(Command::SUCCESS)
        ->and(snapshotsIn($this->backups))->toBe([]);
});

test('a migration to run is backed up first, under the version that can run the backup', function () {
    migrateInstance('0.6.0');
    laterMigration('2099_01_01_000000_add_a_table', "Schema::create('later', fn (\$table) => \$table->id());");

    $this->travel(1)->day();
    expect(migrateInstance('0.7.0'))->toBe(Command::SUCCESS)
        ->and(snapshotsIn($this->backups))->toBe(['pre-migrate-0.6.0-20261011-120000.sqlite'])
        ->and(DB::connection('instance')->getSchemaBuilder()->hasTable('later'))->toBeTrue();

    // The snapshot is the database before the migration.
    config(['database.connections.snapshot' => [
        'driver' => 'sqlite',
        'database' => "{$this->backups}/pre-migrate-0.6.0-20261011-120000.sqlite",
    ]]);
    expect(DB::connection('snapshot')->getSchemaBuilder()->hasTable('later'))->toBeFalse()
        ->and(DB::connection('snapshot')->table('app_versions')->pluck('version')->all())->toBe(['0.6.0']);
    DB::purge('snapshot');
});

test('a migration that fails keeps the backup taken before it through every start that follows', function () {
    migrateInstance('0.6.0');
    laterMigration('2099_01_01_000000_break', "throw new RuntimeException('The migration broke.');");

    foreach (range(1, Backups::KEPT_BEFORE_MIGRATING + 1) as $start) {
        $this->travel(1)->minute();
        expect(fn () => migrateInstance('0.7.0'))->toThrow(RuntimeException::class, 'The migration broke.');
    }

    expect(snapshotsIn($this->backups))->toHaveCount(1)
        ->and(Artisan::output())->toContain('An earlier upgrade did not finish');
});

test('the next upgrade after a finished one takes a backup of its own', function () {
    migrateInstance('0.6.0');
    $broken = laterMigration('2099_01_01_000000_break', "throw new RuntimeException('The migration broke.');");
    expect(fn () => migrateInstance('0.7.0'))->toThrow(RuntimeException::class);

    // The fixed release ships a migration that works instead.
    File::delete($broken);
    laterMigration('2099_01_01_000001_add_a_table', "Schema::create('later', fn (\$table) => \$table->id());");
    $this->travel(1)->minute();
    migrateInstance('0.7.1');

    laterMigration('2099_02_01_000000_add_another_table', "Schema::create('later_still', fn (\$table) => \$table->id());");
    $this->travel(1)->minute();
    migrateInstance('0.8.0');

    expect(snapshotsIn($this->backups))->toHaveCount(2)
        ->and(snapshotsIn($this->backups))->toContain('pre-migrate-0.7.1-20261010-120200.sqlite');
});

test('a failed vacuum leaves no snapshot, temporary copy or upgrade marker', function () {
    migrateInstance('0.6.0');
    laterMigration('2099_01_01_000000_add_a_table', "Schema::create('later', fn (\$table) => \$table->id());");
    $database = DB::connection('instance');
    $database->beforeExecuting(function (string $sql, array $bindings) {
        if (str_starts_with($sql, 'VACUUM INTO')) {
            // SQLite may create the destination before it runs out of space.
            touch($bindings[0]);
            throw new QueryException('instance', $sql, $bindings, new PDOException('database or disk is full'));
        }
    });

    expect(fn () => migrateInstance('0.7.0'))->toThrow(BackupFailed::class);
    expect($database->getSchemaBuilder()->hasTable('later'))->toBeFalse()
        ->and(File::files($this->backups, true))->toBe([]);
});

test('a short write of the upgrade marker stops the migration', function () {
    migrateInstance('0.6.0');
    laterMigration('2099_01_01_000000_add_a_table', "Schema::create('later', fn (\$table) => \$table->id());");
    $marker = "{$this->backups}/unfinished-upgrade";
    File::partialMock()->shouldReceive('put')->once()
        ->withArgs(fn (string $path): bool => $path === $marker)
        ->andReturnUsing(fn (string $path, string $contents) => file_put_contents($path, substr($contents, 0, -1)));

    expect(fn () => migrateInstance('0.7.0'))->toThrow(BackupFailed::class);
    expect(DB::connection('instance')->getSchemaBuilder()->hasTable('later'))->toBeFalse()
        ->and((new Backups($this->backups))->unfinishedUpgrade())->toBeNull();
});

test('an upgrade in the same second cannot overwrite or delete the previous snapshot', function () {
    migrateInstance('0.6.0');
    $database = DB::connection('instance');
    $backups = new Backups($this->backups);
    $first = $backups->snapshotBeforeMigrating($database, '0.6.0');
    $backups->upgradeFinished();
    $checksum = File::hash($first);
    $database->statement('CREATE TABLE changed_since_snapshot (id INTEGER)');
    laterMigration('2099_01_01_000000_add_a_table', "Schema::create('later', fn (\$table) => \$table->id());");

    expect(fn () => migrateInstance('0.7.0'))->toThrow(BackupFailed::class);
    expect($database->getSchemaBuilder()->hasTable('later'))->toBeFalse()
        ->and($backups->unfinishedUpgrade())->toBeNull()
        ->and(File::files($this->backups, true))->toHaveCount(1)
        ->and(File::hash($first))->toBe($checksum);
});

test('only the newest complete backups taken before migrating are counted towards retention', function (int $emptyFiles, bool $future) {
    migrateInstance('0.6.0');
    File::ensureDirectoryExists($this->backups);
    $expected = [];
    foreach (range(1, Backups::KEPT_BEFORE_MIGRATING) as $day) {
        $name = "pre-migrate-2026010{$day}-120000.sqlite";
        $path = "{$this->backups}/{$name}";
        DB::connection('instance')->statement('VACUUM INTO ?', [$path]);
        $date = $future ? now()->addYears(5) : now()->subYears(5);
        touch($path, $date->addDays($day)->getTimestamp());
        if ($day > 1) {
            $expected[] = $name;
        }
    }

    // Older builds could leave empty files after failed upgrades.
    for ($index = 0; $index < $emptyFiles; $index++) {
        $name = "pre-migrate-20260201-12000{$index}.sqlite";
        touch("{$this->backups}/{$name}", now()->subDays(10 - $index)->getTimestamp());
        $expected[] = $name;
    }
    laterMigration('2099_01_01_000000_add_a_table', "Schema::create('later', fn (\$table) => \$table->id());");

    expect(migrateInstance('0.7.0'))->toBe(Command::SUCCESS);
    $expected[] = 'pre-migrate-0.6.0-20261010-120000.sqlite';
    expect(snapshotsIn($this->backups))->toEqualCanonicalizing($expected);
})->with([
    'complete snapshots only' => [0, false],
    'with empty files from earlier attempts' => [4, false],
    'after the clock moved back' => [0, true],
]);

test('a database a newer build migrated stops the start, naming that build', function () {
    migrateInstance('0.9.0');
    DB::connection('instance')->table('migrations')->insert(['migration' => '2099_01_01_000000_from_a_newer_build', 'batch' => 2]);

    expect(migrateInstance('0.8.0'))->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('a newer VideTrack (0.9.0)', '2099_01_01_000000_from_a_newer_build')
        ->and(snapshotsIn($this->backups))->toBe([])
        ->and(DB::connection('instance')->table('app_versions')->pluck('version')->all())->toBe(['0.9.0']);
});
