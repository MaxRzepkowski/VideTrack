<?php

use App\Enums\TaskRunStatus;
use App\Models\MaintenanceCheckState;
use App\Models\NotificationChannel;
use App\Models\TaskRun;
use App\Models\User;
use App\Support\Database\BackupManifest;
use App\Support\Database\Backups;
use App\Support\Database\RestoreRefused;
use App\Tasks\TaskName;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->volume = scratchDirectory('volume');
    $this->database = "{$this->volume}/database.sqlite";
    $this->backups = Backups::beside($this->database);
    File::ensureDirectoryExists("{$this->volume}/backups");
});

/** A migrated database with a marker distinguishing it from the other copies. */
function databaseFile(string $path, string $mark): void
{
    touch($path);
    $connection = DB::connectUsing('scratch-file', ['driver' => 'sqlite', 'database' => $path], force: true);
    copyTestSchema($connection);
    $connection->statement('CREATE TABLE marks (mark TEXT)');
    $connection->insert('INSERT INTO marks (mark) VALUES (?)', [$mark]);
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
        ->and(File::glob("{$this->database}.restoring*"))->toBe([])
        ->and($aside)->toBe("{$this->volume}/backups/pre-restore-20261010-120000.sqlite")
        ->and(File::get("{$aside}-wal"))->toBe('the log of today')
        ->and(File::get("{$aside}-shm"))->toBe('the index of that log')
        ->and(markOf((string) $aside))->toBe('today');
});

test('a backup is found by its path too, and restores where no database is left', function () {
    databaseFile($backup = scratchPath('backup'), 'yesterday');

    expect($this->backups->restore($backup, $this->database))->toBeNull()
        ->and(markOf($this->database))->toBe('yesterday')
        ->and(fileperms($this->database) & 0777)->toBe(0600);
});

test('a snapshot from an earlier schema restores before the next start migrates it', function (string $through) {
    $source = "{$this->volume}/previous.sqlite";
    touch($source);
    config(['database.connections.previous' => ['driver' => 'sqlite', 'database' => $source]]);
    $paths = array_filter(File::glob(database_path('migrations/*.php')), fn (string $path) => substr(basename($path), 0, 10) <= $through);
    expect(Artisan::call('migrate', ['--database' => 'previous', '--path' => $paths, '--realpath' => true, '--force' => true]))->toBe(0);
    $snapshot = $this->backups->snapshotBeforeMigrating(DB::connection('previous'), null);
    DB::purge('previous');

    $this->backups->restore($snapshot, $this->database);

    $restored = new PDO("sqlite:{$this->database}");
    expect($restored->query('SELECT COUNT(*) FROM migrations')->fetchColumn())->toBe(count($paths));
})->with(['initial schema' => '2026_11_15', 'before notification memory' => '2026_12_08']);

test('an orphaned journal cannot be replayed into the incoming database', function () {
    databaseFile("{$this->volume}/backups/yesterday.sqlite", 'yesterday');
    File::put("{$this->database}-wal", 'an orphaned journal');

    expect(fn () => $this->backups->restore('yesterday.sqlite', $this->database))->toThrow(RestoreRefused::class)
        ->and(File::get("{$this->database}-wal"))->toBe('an orphaned journal')
        ->and(File::glob("{$this->database}*"))->toBe(["{$this->database}-wal"]);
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
    'different application' => [function (string $path) {
        $other = new PDO("sqlite:{$path}");
        $other->exec('CREATE TABLE migrations (migration TEXT, batch INTEGER)');
        $other->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $other->exec("INSERT INTO migrations VALUES ('2026_01_01_000000_create_orders_table', 1)");
    }, 'not a VideTrack database'],
    'missing migrations' => [function (string $path) {
        databaseFile($path, 'incomplete');
        (new PDO("sqlite:{$path}"))->exec('DELETE FROM migrations');
    }, 'not a VideTrack database'],
    'missing history' => [function (string $path) {
        databaseFile($path, 'incomplete');
        (new PDO("sqlite:{$path}"))->exec('DROP TABLE plays');
    }, 'not a VideTrack database'],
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
        ->doesntExpectOutputToContain('The delivery history is incomplete.')
        ->expectsOutput('The database is restored; start VideTrack again.')
        ->expectsOutput("The database it replaced is in {$this->volume}/backups/pre-restore-20261010-120000.sqlite.")
        ->assertSuccessful();

    expect(markOf($this->database))->toBe('yesterday');
});

test('a restore warns about repeated notifications when delivery records are unavailable', function (bool $hasOriginal) {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);
    databaseFile("{$this->volume}/backups/yesterday.sqlite", 'yesterday');
    if ($hasOriginal) {
        databaseFile($this->database, 'today');
        DB::connection('instance')->statement('DROP TABLE notification_memory');
        DB::purge('instance');
    }

    $this->artisan('vide:backup:restore', ['backup' => 'yesterday.sqlite', '--database' => 'instance'])
        ->expectsOutput('Warning: The delivery history is incomplete. When VideTrack catches up, notifications sent since the backup may go out again.')
        ->assertSuccessful();

    expect(markOf($this->database))->toBe('yesterday');
})->with(['lost disk' => false, 'earlier schema' => true]);

test('the command restores nothing from a backup it cannot use', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);

    $this->artisan('vide:backup:restore', ['backup' => 'missing.sqlite', '--database' => 'instance'])
        ->expectsOutput('Nothing was restored. There is no backup missing.sqlite.')
        ->assertExitCode(Command::FAILURE);
});

/** A database of yesterday compressed as a nightly backup is, with its manifest. */
function nightlyBackup(string $volume, CarbonImmutable $madeAt, int $accounts = 1): string
{
    databaseFile("{$volume}/yesterday.sqlite", 'yesterday');
    $backup = "{$volume}/backups/database/videtrack-{$madeAt->format('Ymd-His')}.sqlite.gz";
    File::ensureDirectoryExists(dirname($backup));
    Backups::stream("{$volume}/yesterday.sqlite", "compress.zlib://{$backup}");
    File::put(BackupManifest::pathFor($backup), (string) json_encode((new BackupManifest('0.6.0', null, $madeAt, $accounts, (string) hash_file('sha256', $backup)))->toArray()));

    return $backup;
}

test('a compressed backup is unpacked on the way, once it matches the checksum its manifest keeps', function () {
    databaseFile($this->database, 'today');
    $backup = nightlyBackup($this->volume, now()->toImmutable());

    $this->backups->restore($backup, $this->database);

    expect(markOf($this->database))->toBe('yesterday');

    File::append($backup, 'a byte the disk flipped');
    $this->travel(1)->second();

    expect(fn () => $this->backups->restore($backup, $this->database))->toThrow(RestoreRefused::class, 'does not match the checksum')
        ->and(markOf($this->database))->toBe('yesterday');
});

test('a compressed backup cut short is refused', function (int $remove) {
    databaseFile($this->database, 'today');
    $backup = nightlyBackup($this->volume, now()->toImmutable());
    File::delete(BackupManifest::pathFor($backup));
    File::put($backup, substr(File::get($backup), 0, -$remove));

    expect(fn () => $this->backups->restore($backup, $this->database))->toThrow(RestoreRefused::class)
        ->and(markOf($this->database))->toBe('today');
})->with(['interrupted stream' => 1024, 'missing footer' => 8]);

test('a backup whose manifest cannot be read is refused', function () {
    databaseFile($this->database, 'today');
    $backup = nightlyBackup($this->volume, now()->toImmutable());
    File::put(BackupManifest::pathFor($backup), '{"format": "videtrack-database-backup"');

    expect(fn () => $this->backups->restore($backup, $this->database))->toThrow(RestoreRefused::class, 'manifest cannot be read')
        ->and(markOf($this->database))->toBe('today');
});

test('a nightly backup unpacked by hand restores without the manifest of the compressed file', function () {
    databaseFile($this->database, 'today');
    $backup = nightlyBackup($this->volume, now()->toImmutable());
    $unpacked = substr($backup, 0, -strlen('.gz'));
    Backups::stream("compress.zlib://{$backup}", $unpacked);

    $this->backups->restore($unpacked, $this->database);

    expect(markOf($this->database))->toBe('yesterday');
});

test('the command finds a nightly backup by its name and says what its manifest holds', function () {
    databaseFile($this->database, 'today');
    $backup = nightlyBackup($this->volume, CarbonImmutable::parse('2026-10-09 03:00:00'), accounts: 3);
    // Beside the database, where an instance keeps them unless the operator points them elsewhere.
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database], 'tracker.backups.directory' => null]);

    $this->artisan('vide:backup:restore', ['backup' => basename($backup), '--database' => 'instance'])
        ->expectsOutput('The backup was made at 2026-10-09 03:00:00 by VideTrack 0.6.0, with 3 accounts.')
        ->assertSuccessful();

    expect(markOf($this->database))->toBe('yesterday');
});

/** A notification as the instance writes it, and what it said remembered beside it. */
function sentNotification(User $user, string $key): void
{
    DB::connection('instance')->table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'media-event', 'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id, 'data' => json_encode(['key' => $key]), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('instance')->table('notification_memory')->insert(['user_id' => $user->id, 'key' => $key, 'said_at' => now()]);
}

test('a restored database drops the work its queue held, ends the runs it showed at work and keeps what went out since', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database], 'queue.default' => 'database']);
    touch($this->database);
    copyTestSchema(DB::connection('instance'));

    $user = User::factory()->connection('instance')->create();
    $channel = NotificationChannel::factory()->connection('instance')->for($user)->create(['digest_sent_at' => '2026-10-09 08:00:00']);
    DB::connection('instance')->table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    TaskRun::on('instance')->create(['name' => TaskName::RefreshCatalog->value, 'status' => TaskRunStatus::Started, 'queued_at' => now()]);
    MaintenanceCheckState::factory()->connection('instance')->create(['code' => 'backups', 'status' => TaskRunStatus::Started, 'run_id' => (string) Str::uuid()]);
    DB::connection('instance')->statement('VACUUM INTO ?', ["{$this->volume}/backups/last-night.sqlite"]);

    // After the backup: a notification went out, the digest too, and an account came that the backup does not hold.
    sentNotification($user, 'premiere:movie:603');
    $channel->update(['digest_sent_at' => '2026-10-10 08:00:00']);
    sentNotification(User::factory()->connection('instance')->create(), 'premiere:movie:604');
    DB::purge('instance');

    $this->artisan('vide:backup:restore', ['backup' => 'last-night.sqlite', '--database' => 'instance'])
        ->expectsOutput('Dropped 1 queued jobs the backup held.')
        ->expectsOutput('Ended 2 runs the backup showed at work.')
        ->expectsOutput('Carried over 1 notification sent after the backup.')
        ->doesntExpectOutputToContain('The delivery history is incomplete.')
        ->assertSuccessful();

    $restored = DB::connection('instance');
    expect($restored->table('jobs')->count())->toBe(0)
        ->and($restored->table('task_runs')->value('status'))->toBe(TaskRunStatus::Failure->value)
        ->and($restored->table('task_runs')->value('summary'))->toBe(__('tasks.run_cut_off_by_restore'))
        ->and(MaintenanceCheckState::on('instance')->count())->toBe(0)
        ->and($restored->table('notifications')->pluck('data')->all())->toBe([json_encode(['key' => 'premiere:movie:603'])])
        ->and($restored->table('notification_memory')->pluck('key')->all())->toBe(['premiere:movie:603'])
        ->and($restored->table('notification_channels')->value('digest_sent_at'))->toBe('2026-10-10 08:00:00');
});

test('a backup from before the notification memory gets each carried notification its key back, for its migration to remember', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);
    touch($this->database);
    copyTestSchema(DB::connection('instance'));
    $user = User::factory()->connection('instance')->create();

    // The backup is of the schema before: the key on the notification, no memory.
    $instance = DB::connection('instance');
    $memorySchema = (string) $instance->table('sqlite_master')->where('name', 'notification_memory')->where('type', 'table')->value('sql');
    $instance->statement('ALTER TABLE notifications ADD COLUMN dedup_key varchar');
    $instance->statement('DROP TABLE notification_memory');
    $instance->statement('VACUUM INTO ?', ["{$this->volume}/backups/last-night.sqlite"]);
    $instance->statement('ALTER TABLE notifications DROP COLUMN dedup_key');
    $instance->statement($memorySchema);

    sentNotification($user, 'premiere:movie:603');
    DB::purge('instance');

    $this->artisan('vide:backup:restore', ['backup' => 'last-night.sqlite', '--database' => 'instance'])
        ->expectsOutput('Carried over 1 notification sent after the backup.')
        ->expectsOutput('Warning: The delivery history is incomplete. When VideTrack catches up, notifications sent since the backup may go out again.')
        ->assertSuccessful();

    expect(DB::connection('instance')->table('notifications')->pluck('dedup_key')->all())->toBe(['premiere:movie:603']);
});

test('a failed cleanup of the restored queue leaves the previous database in place', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database], 'queue.default' => 'database']);
    databaseFile($this->database, 'current');
    $backup = "{$this->volume}/backups/last-night.sqlite";
    databaseFile($backup, 'old');
    $source = DB::connectUsing('source', ['driver' => 'sqlite', 'database' => $backup], force: true);
    $source->table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    $source->statement("CREATE TRIGGER keep_jobs BEFORE DELETE ON jobs BEGIN SELECT RAISE(FAIL, 'busy'); END");
    DB::purge('source');

    $this->artisan('vide:backup:restore', ['backup' => 'last-night.sqlite', '--database' => 'instance'])
        ->expectsOutput('Nothing was restored. The backup could not be prepared for startup.')
        ->assertFailed();

    expect(markOf($this->database))->toBe('current')
        ->and(markOf($backup))->toBe('old');
});

test('a failed last move after reading the previous database preserves its committed journal', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);
    databaseWithJournal($this->database);
    databaseFile("{$this->volume}/backups/old.sqlite", 'old');
    File::partialMock()->shouldReceive('move')->andReturnUsing(function (string $from, string $to) {
        return basename($from) !== 'incoming.sqlite' && rename($from, $to);
    });

    $this->artisan('vide:backup:restore', ['backup' => 'old.sqlite', '--database' => 'instance'])->assertFailed();

    expect(File::isFile($this->database))->toBeTrue()
        ->and(markOf($this->database))->toBe(900);
});

test('failure to write known notification history aborts replacement', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);
    databaseFile($this->database, 'current');
    $owner = User::factory()->connection('instance')->create();
    $instance = DB::connection('instance');
    $instance->statement("CREATE TRIGGER reject_memory BEFORE INSERT ON notification_memory BEGIN SELECT RAISE(FAIL, 'busy'); END");
    $instance->statement('VACUUM INTO ?', ["{$this->volume}/backups/old.sqlite"]);
    $instance->statement('DROP TRIGGER reject_memory');
    sentNotification($owner, 'premiere:movie:603');
    DB::purge('instance');

    $this->artisan('vide:backup:restore', ['backup' => 'old.sqlite', '--database' => 'instance'])->assertFailed();
    expect(DB::connection('instance')->table('notification_memory')->value('key'))->toBe('premiere:movie:603');
});

test('a replaced database that cannot be read leaves nothing to carry over, and the operator hears so', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);
    touch($this->database);
    copyTestSchema(DB::connection('instance'));
    DB::connection('instance')->statement('VACUUM INTO ?', ["{$this->volume}/backups/last-night.sqlite"]);
    DB::purge('instance');
    File::put($this->database, 'what a failing disk left');

    $this->artisan('vide:backup:restore', ['backup' => 'last-night.sqlite', '--database' => 'instance'])
        ->expectsOutput('Warning: The delivery history is incomplete. When VideTrack catches up, notifications sent since the backup may go out again.')
        ->expectsOutput('The database is restored; start VideTrack again.')
        ->assertSuccessful();
});

test('a topic said again since the backup comes over with its later value', function () {
    config(['database.connections.instance' => ['driver' => 'sqlite', 'database' => $this->database]]);
    touch($this->database);
    copyTestSchema(DB::connection('instance'));
    $user = User::factory()->connection('instance')->create();
    $topic = ['user_id' => $user->id, 'key' => 'date_changed:movie:603'];
    DB::connection('instance')->table('notification_memory')->insert([...$topic, 'value' => 'date_changed:movie:603:2027-03-01', 'said_at' => '2026-10-01 08:00:00']);
    DB::connection('instance')->statement('VACUUM INTO ?', ["{$this->volume}/backups/last-night.sqlite"]);

    // After the backup the date moved, and that was said.
    DB::connection('instance')->table('notification_memory')->where('key', $topic['key'])->update(['value' => 'date_changed:movie:603:2027-05-01', 'said_at' => '2026-10-09 08:00:00']);
    DB::purge('instance');

    $this->artisan('vide:backup:restore', ['backup' => 'last-night.sqlite', '--database' => 'instance'])->assertSuccessful();

    expect(DB::connection('instance')->table('notification_memory')->where($topic)->value('value'))->toBe('date_changed:movie:603:2027-05-01');
});

/** A stopped instance with a committed update still in its journal. */
function databaseWithJournal(string $path, bool $restart = false): void
{
    migratedScratchDatabase('uncheckpointed');
    $db = DB::connection('scratch');
    $db->statement('CREATE TABLE marks (mark INTEGER)');
    $db->statement('INSERT INTO marks VALUES (100)');
    $db->statement('PRAGMA journal_mode=WAL');
    $db->statement('PRAGMA wal_autocheckpoint=0');
    $db->select('PRAGMA wal_checkpoint(TRUNCATE)');
    $db->update('UPDATE marks SET mark=500');
    if ($restart) {
        $db->update('UPDATE marks SET mark=700');
        $db->select('PRAGMA wal_checkpoint(RESTART)');
    }
    $db->update('UPDATE marks SET mark=900');

    foreach (['', '-wal', '-shm'] as $suffix) {
        File::copy($db->getDatabaseName().$suffix, $path.$suffix);
    }
    DB::purge('scratch');
}

test('restoring a database reads committed log entries on a copy and leaves the source untouched', function () {
    $source = "{$this->volume}/previous.sqlite";
    databaseWithJournal($source);
    $hashes = fn () => array_map(fn (string $file) => hash_file('sha256', $file), File::glob("{$source}*"));
    $before = $hashes();

    $this->backups->restore($source, $this->database);

    expect(File::glob("{$this->database}*"))->toBe([$this->database])
        ->and(markOf($this->database))->toBe(900)
        ->and($hashes())->toBe($before);
});

test('undoing a restore recovers the replaced database including its log', function () {
    databaseWithJournal($this->database);
    databaseFile("{$this->volume}/backups/yesterday.sqlite", 'yesterday');
    $aside = $this->backups->restore('yesterday.sqlite', $this->database);
    expect(markOf($this->database))->toBe('yesterday');
    $this->travel(1)->second();

    $this->backups->restore($aside, $this->database);

    expect(markOf($this->database))->toBe(900);
});

test('whole frames left over from an earlier checkpoint do not prevent a restore', function () {
    $source = "{$this->volume}/previous.sqlite";
    databaseWithJournal($source, restart: true);

    $this->backups->restore($source, $this->database);

    expect(markOf($this->database))->toBe(900);
});

test('a broken write-ahead log cannot silently restore an earlier state', function (Closure $damage) {
    databaseFile($this->database, 'today');
    $source = "{$this->volume}/previous.sqlite";
    databaseWithJournal($source);
    File::put("{$source}-wal", $damage(File::get("{$source}-wal")));

    expect(fn () => $this->backups->restore($source, $this->database))->toThrow(RestoreRefused::class)
        ->and(markOf($this->database))->toBe('today')
        ->and(File::glob("{$this->database}*"))->toBe([$this->database]);
})->with([
    'broken header' => [fn (string $log) => 'damaged'],
    'last frame cut short after an earlier commit' => [fn (string $log) => substr($log, 0, -1)],
]);

test('when any restore move fails the original files and unfinished upgrade are kept', function (int $failAt) {
    databaseWithJournal($this->database);
    $source = "{$this->volume}/backups/yesterday.sqlite";
    databaseFile($source, 'yesterday');
    File::put("{$this->volume}/backups/unfinished-upgrade", basename($source));
    $moves = 0;
    File::partialMock()->shouldReceive('move')->andReturnUsing(function (string $from, string $to) use (&$moves, $failAt) {
        if (++$moves === $failAt) {
            if ($to === test()->database) {
                throw new ErrorException('Cannot move the replacement.');
            }

            return false;
        }

        return rename($from, $to);
    });

    expect(fn () => $this->backups->restore($source, $this->database))->toThrow(RestoreRefused::class)
        ->and(File::glob("{$this->volume}/backups/pre-restore-*"))->toBe([])
        ->and(File::glob("{$this->database}*"))->toEqualCanonicalizing([$this->database, "{$this->database}-wal", "{$this->database}-shm"])
        ->and($this->backups->unfinishedUpgrade())->toBe($source)
        ->and(markOf($this->database))->toBe(900);
})->with(['database' => 1, 'log' => 2, 'index' => 3, 'replacement' => 4]);
