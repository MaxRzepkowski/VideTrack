<?php

use App\Enums\TaskRunStatus;
use App\Integrations\VideTrack\Backup\BackupWriter;
use App\Jobs\RunMaintenanceChecks;
use App\Models\MaintenanceCheckState;
use App\Models\TaskRun;
use App\Support\Database\BackupManifest;
use App\Support\Database\Backups;
use App\Support\Database\SqliteFile;
use App\Tasks\Backups\AccountBackups;
use App\Tasks\Backups\BackupDirectory;
use App\Tasks\Backups\Retention;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Checks\ScheduledBackups;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\MaintenanceRegistry;
use App\Tasks\Maintenance\MaintenanceWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Fakes\FakeDiskSpace;

beforeEach(function () {
    $this->travelTo(now()->setTime(3, 0));
    config(['tracker.backups.enabled' => true, 'queue.default' => 'database']);
    migratedScratchDatabase('backup-recovery');
    $database = DB::connection('scratch');
    $database->statement('CREATE TABLE marks (mark TEXT)');
    $database->insert("INSERT INTO marks (mark) VALUES ('before')");
    $directory = new BackupDirectory(scratchDirectory('nightly'));
    $this->series = $directory->database();
    $retention = Retention::configured();
    app()->instance(ScheduledBackups::class, new ScheduledBackups(
        SqliteFile::of($database), $directory, $retention, new FakeDiskSpace,
        new AccountBackups($directory, app(BackupWriter::class), $retention),
    ));
    $registry = new MaintenanceRegistry(app());
    $registry->register(ScheduledBackups::CODE, ScheduledBackups::class);
    app()->instance(MaintenanceRegistry::class, $registry);
});

function expectNightlyBackup(string $mark, int $count = 1): void
{
    $files = test()->series->all();
    expect($files)->toHaveCount($count);
    $backup = array_key_first($files);
    expect(BackupManifest::of($backup)?->matches($backup))->toBeTrue();
    $copy = scratchPath('nightly-copy');
    File::put($copy, file_get_contents("compress.zlib://{$backup}"));
    $db = DB::connectUsing('nightly-copy', ['driver' => 'sqlite', 'database' => $copy], force: true);
    expect($db->scalar('PRAGMA integrity_check'))->toBe('ok')
        ->and($db->scalar('SELECT mark FROM marks'))->toBe($mark);
    DB::purge('nightly-copy');
}

function expectOneFreshBackup(MaintenanceCheckState $previous): void
{
    test()->artisan('tasks:catch-up')->assertSuccessful();
    test()->artisan('tasks:catch-up')->assertSuccessful();
    expect(DB::table('jobs')->where('payload->displayName', RunMaintenanceChecks::class)->count())->toBe(1)
        ->and(MaintenanceCheckState::query()->sole()->run_id)->not->toBe($previous->run_id);
    // Catch-up also queued unrelated tasks ahead of the backup.
    DB::table('jobs')->where('payload->displayName', '!=', RunMaintenanceChecks::class)->update(['queue' => 'other']);
    workOnce();
    expectNightlyBackup('before');
}

test('the backup window leaves one readable database on the database queue', function () {
    app(MaintenanceChecks::class)->queueWindow(MaintenanceWindow::Backup);
    workOnce();

    expectNightlyBackup('before');
});

test('one backup waits for a busy worker through repeated catch-up passes', function () {
    $checks = app(MaintenanceChecks::class);
    $checks->queueWindow(MaintenanceWindow::Backup);
    $this->travel(30)->minutes();
    $this->artisan('tasks:catch-up')->assertSuccessful();
    $this->artisan('tasks:catch-up')->assertSuccessful();

    expect(DB::table('jobs')->where('payload->displayName', RunMaintenanceChecks::class)->count())->toBe(1)
        ->and(MaintenanceCheckState::query()->sole()->status)->toBe(TaskRunStatus::Pending)
        ->and($checks->runNow(ScheduledBackups::CODE))->toBeFalse();
    workOnce();
    expectNightlyBackup('before');
});

test('a stopped worker finishes its backup on restart', function (bool $legacy) {
    $job = new RunMaintenanceChecks([ScheduledBackups::CODE]);
    dispatch($job);
    if ($legacy) {
        DB::table('jobs')->update(['payload->maxTries' => 1]);
    }
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);
    $state = MaintenanceCheckState::factory()->started(now())->create(['code' => ScheduledBackups::CODE, 'run_id' => $job->runId]);

    $this->travel(3)->minutes();
    $this->artisan('vide:queue:recover')->assertSuccessful();
    $this->artisan('tasks:catch-up')->assertSuccessful();
    workOnce();

    expect($state->refresh()->status)->toBe(TaskRunStatus::Success)
        ->and(app(MaintenanceChecks::class)->overdueWindows(now()))->toBe([]);
    expectNightlyBackup('before');
})->with(['current job' => false, 'job queued with one try' => true]);

test('a retry keeps a verified backup and replaces an unfinished one', function (string $interruption) {
    $job = new RunMaintenanceChecks([ScheduledBackups::CODE]);
    dispatch($job);
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);
    $state = MaintenanceCheckState::factory()->started(now())->create(['code' => ScheduledBackups::CODE, 'run_id' => $job->runId]);
    app(ScheduledBackups::class)->run(new CheckReport);
    $backup = array_key_first($this->series->all());
    match ($interruption) {
        'missing manifest' => File::delete(BackupManifest::pathFor($backup)),
        'bad manifest' => File::put(BackupManifest::pathFor($backup), '{}'),
        'bad copy' => File::put($backup, 'unfinished'),
        default => null,
    };
    DB::connection('scratch')->update("UPDATE marks SET mark = 'after'");

    $this->travel(3)->minutes();
    $this->artisan('vide:queue:recover')->assertSuccessful();
    workOnce();

    expect($state->refresh()->status)->toBe(TaskRunStatus::Success);
    expectNightlyBackup($interruption === 'after manifest' ? 'before' : 'after');
})->with(['after manifest', 'missing manifest', 'bad manifest', 'bad copy']);

test('a retry in the next backup window takes a fresh snapshot with the new date', function (bool $manifest) {
    $checks = app(MaintenanceChecks::class);
    $checks->queueWindow(MaintenanceWindow::Backup);
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);
    $state = MaintenanceCheckState::query()->sole();
    $state->update(['status' => TaskRunStatus::Started, 'started_at' => now()]);
    app(ScheduledBackups::class)->run(new CheckReport);
    $first = array_key_first($this->series->all());
    if (! $manifest) {
        File::delete(BackupManifest::pathFor($first));
    }

    $this->travel(1)->day();
    $this->travel(3)->minutes();
    DB::connection('scratch')->update("UPDATE marks SET mark = 'after'");
    $this->artisan('vide:queue:recover')->assertSuccessful();
    workOnce();
    $this->artisan('tasks:catch-up')->assertSuccessful();

    $fresh = $this->series->pathFor(now()->toImmutable());
    expect($state->refresh()->status)->toBe(TaskRunStatus::Success)
        ->and($state->started_at->eq(now()))->toBeTrue()
        ->and(BackupManifest::of($fresh)?->madeAt->eq(now()))->toBeTrue()
        ->and(DB::table('jobs')->where('payload->displayName', RunMaintenanceChecks::class)->count())->toBe(0);
    expectNightlyBackup('after', 2);
})->with(['after manifest' => true, 'missing manifest' => false]);

test('after repeated interruptions the exhausted check reports failure until its next window', function () {
    $job = new RunMaintenanceChecks([ScheduledBackups::CODE]);
    dispatch($job);
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => RunMaintenanceChecks::ATTEMPTS]);
    $state = MaintenanceCheckState::factory()->started(now())->create(['code' => ScheduledBackups::CODE, 'run_id' => $job->runId]);

    $this->artisan('vide:queue:recover')->assertSuccessful();
    workOnce();

    $checks = app(MaintenanceChecks::class);
    expect($state->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and(TaskRun::query()->sole()->status)->toBe(TaskRunStatus::Failure)
        ->and($checks->overdueWindows(now()))->toBe([])
        ->and($this->series->all())->toBe([]);
    $this->travel(1)->day();
    expect($checks->overdueWindows(now()))->toBe([MaintenanceWindow::Backup]);
    $checks->queueWindow(MaintenanceWindow::Backup);
    workOnce();
    expectNightlyBackup('before');
});

test('exhausted attempts reported the next day leave that backup window due', function (TaskRunStatus $status) {
    $checks = app(MaintenanceChecks::class);
    $checks->queueWindow(MaintenanceWindow::Backup);
    $state = MaintenanceCheckState::query()->sole();
    if ($status === TaskRunStatus::Started) {
        $this->travel(1)->minute();
        $state->update(['status' => $status, 'started_at' => now()]);
    }
    $interruptedAt = now();
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp(), 'attempts' => RunMaintenanceChecks::ATTEMPTS]);

    $this->travel(1)->day();
    $this->travel(3)->minutes();
    $this->artisan('vide:queue:recover')->assertSuccessful();
    workOnce();

    expect($state->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and($state->checked_at->eq($interruptedAt))->toBeTrue()
        ->and(TaskRun::query()->sole()->status)->toBe(TaskRunStatus::Failure)
        ->and($checks->overdueWindows(now()))->toBe([MaintenanceWindow::Backup]);
    expectOneFreshBackup($state);
})->with([TaskRunStatus::Pending, TaskRunStatus::Started]);

test('a cleared queue lets the next backup window catch up once', function (TaskRunStatus $status) {
    $checks = app(MaintenanceChecks::class);
    $checks->queueWindow(MaintenanceWindow::Backup);
    $state = MaintenanceCheckState::query()->sole();
    if ($status === TaskRunStatus::Started) {
        $state->update(['status' => $status, 'started_at' => now()]);
    }
    DB::table('jobs')->delete();

    $this->travel(1)->day();
    $this->artisan('vide:queue:recover')->assertSuccessful();
    expectOneFreshBackup($state);
})->with([TaskRunStatus::Pending, TaskRunStatus::Started]);

test('an interruption just before publication leaves only the previous backup and a retry restores the same data', function () {
    $task = app(ScheduledBackups::class);
    $task->run(new CheckReport);
    $previous = array_key_first($this->series->all());
    $this->travel(1)->day();
    $path = $this->series->pathFor(now()->toImmutable());
    $files = File::getFacadeRoot();
    File::partialMock()->shouldReceive('move')->once()->with("{$path}.part", $path)
        ->andThrow(new RuntimeException('Interrupted before publication'));

    try {
        expect(fn () => $task->run(new CheckReport))->toThrow(RuntimeException::class, 'Interrupted before publication');
    } finally {
        File::swap($files);
    }
    expect(array_keys($this->series->all()))->toBe([$previous])
        ->and(File::glob("{$path}*"))->toBeEmpty();

    $task->run(new CheckReport);
    expectNightlyBackup('before', 2);
    $restore = function (string $source) {
        $database = scratchDirectory('restore').'/database.sqlite';
        Backups::beside($database)->restore($source, $database);
        $copy = DB::connectUsing('restored', ['driver' => 'sqlite', 'database' => $database], force: true);
        try {
            return [$copy->scalar('PRAGMA integrity_check'), $copy->scalar('SELECT mark FROM marks'), $copy->table('migrations')->orderBy('id')->pluck('migration')->all()];
        } finally {
            DB::purge('restored');
        }
    };
    expect($restore($path))->toBe($restore($previous))
        ->and(File::glob(dirname($path).'/*.part'))->toBeEmpty();
});
