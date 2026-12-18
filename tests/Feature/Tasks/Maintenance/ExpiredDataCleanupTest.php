<?php

use App\Integrations\Import\ImportSourceRegistry;
use App\Integrations\Import\ImportUploads;
use App\Models\MaintenanceCheckState;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\ExpiredKind;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\MaintenanceRegistry;
use App\Tasks\Maintenance\MaintenanceWindow;
use App\Tasks\TaskName;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

function cleanExpired(): MaintenanceCheckState
{
    app(MaintenanceChecks::class)->perform('run-of-alex', [ExpiredDataCleanup::CODE]);

    return MaintenanceCheckState::query()->where('code', ExpiredDataCleanup::CODE)->sole();
}

test('expired rows of the database cache go, whichever store the cache uses now', function (string $store) {
    config(['cache.default' => $store]);
    $table = config()->string('cache.stores.database.table');
    DB::table($table)->insert([
        ['key' => 'expired-of-alex', 'value' => 'x', 'expiration' => now()->subMinute()->getTimestamp()],
        ['key' => 'fresh-of-alex', 'value' => 'x', 'expiration' => now()->addMinute()->getTimestamp()],
    ]);

    $state = cleanExpired();
    $left = DB::table($table)->pluck('key')->all();

    expect($left)->toContain('fresh-of-alex')
        ->and($left)->not->toContain('expired-of-alex')
        ->and(collect(CheckLine::listFromStored($state->result))->firstWhere('subject', ExpiredKind::Cache->value)->state->wording())
        ->toBe(__('tasks.removed_count', ['count' => 1]));
})->with(['the database' => ['database'], 'files, after it moved off the database' => ['file']]);

test('expired files of the file cache go, the rest stay', function () {
    config(['cache.stores.file.path' => scratchDirectory('cache')]);
    $files = Cache::store('file');
    $files->put('answer-of-alex', 'x', now()->addMinute());
    $files->put('day-of-alex', 'x', now()->addDay());
    $files->forever('key-of-alex', 'x');
    File::put(config()->string('cache.stores.file.path').'/notes-of-alex', 'not an entry');
    $this->travel(1)->hour();

    $state = cleanExpired();

    expect($files->get('day-of-alex'))->toBe('x')
        ->and($files->get('key-of-alex'))->toBe('x')
        ->and(File::allFiles(config()->string('cache.stores.file.path')))->toHaveCount(3)
        ->and(collect(CheckLine::listFromStored($state->result))->firstWhere('subject', ExpiredKind::Cache->value)->state->wording())
        ->toBe(__('tasks.removed_count', ['count' => 1]));
});

test('old task runs go, and the run that removed something says so in the history', function () {
    $old = TaskRun::queueTask(TaskName::RefreshCollections->value);
    $old->forceFill(['created_at' => now()->subDays(config()->integer('tracker.retention.task_runs_days') + 1)])->save();
    $fresh = TaskRun::queueTask(TaskName::RefreshCollections->value);

    cleanExpired();

    expect(TaskRun::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(TaskRun::query()->whereKey($fresh->id)->exists())->toBeTrue()
        ->and(TaskRun::query()->where('name', MaintenanceChecks::historyName(ExpiredDataCleanup::CODE))->sole()->summary)
        ->toBe(__('tasks.removed_expired_data', ['runs' => 1, 'cache' => 0, 'jobs' => 0, 'notifications' => 0, 'deliveries' => 0, 'views' => 0, 'uploads' => 0, 'resets' => 0]));
});

test('a reset link past its hour goes, one still open stays', function () {
    $table = config()->string('auth.passwords.users.table');
    $hour = config()->integer('auth.passwords.users.expire');
    DB::table($table)->insert([
        ['email' => 'alex@example.com', 'token' => 'hash-of-alex', 'created_at' => now()->subMinutes($hour + 1)],
        ['email' => 'sam@example.com', 'token' => 'hash-of-sam', 'created_at' => now()->subMinutes($hour - 1)],
    ]);

    $state = cleanExpired();

    expect(DB::table($table)->pluck('email')->all())->toBe(['sam@example.com'])
        ->and(collect(CheckLine::listFromStored($state->result))->firstWhere('subject', ExpiredKind::PasswordResets->value)->state->wording())
        ->toBe(__('tasks.removed_count', ['count' => 1]));
});

test('a quiet night leaves no history', function () {
    cleanExpired();

    expect(TaskRun::query()->count())->toBe(0);
});

test('the clean-up runs with the other night checks', function () {
    expect(app(MaintenanceRegistry::class)->applicable(MaintenanceWindow::Nightly))->toHaveKey(ExpiredDataCleanup::CODE);
});

/** An import's upload, stashed $hoursAgo hours ago; answers its path. */
function stashedUpload(string $name, float $hoursAgo): string
{
    $path = Storage::disk('local')->path("imports/{$name}");
    File::ensureDirectoryExists(dirname($path));
    File::put($path, 'export-of-alex');
    touch($path, (int) now()->subSeconds((int) round($hoursAgo * 3600))->getTimestamp());

    return $path;
}

test('a file left behind by an import that never finished goes once nothing could still read it', function () {
    Storage::fake('local');
    $hours = config()->integer('tracker.retention.import_uploads_hours');
    $left = stashedUpload('left.zip', $hours + 1);
    $fresh = stashedUpload('fresh.zip', $hours - 1);

    $state = cleanExpired();

    expect(File::exists($left))->toBeFalse()
        ->and(File::exists($fresh))->toBeTrue()
        ->and(collect(CheckLine::listFromStored($state->result))->firstWhere('subject', ExpiredKind::ImportUploads->value)->state->wording())
        ->toBe(__('tasks.removed_count', ['count' => 1]))
        ->and(TaskRun::query()->where('name', MaintenanceChecks::historyName(ExpiredDataCleanup::CODE))->sole()->summary)
        ->toBe(__('tasks.removed_expired_data', ['runs' => 0, 'cache' => 0, 'jobs' => 0, 'notifications' => 0, 'deliveries' => 0, 'views' => 0, 'uploads' => 1, 'resets' => 0]));
});

test('an import still waiting in the queue keeps every file stashed since it was queued', function () {
    Storage::fake('local');
    $hours = config()->integer('tracker.retention.import_uploads_hours');
    $waiting = TaskRun::queueTask(ImportSourceRegistry::taskName('trakt'), User::factory()->create()->id);
    $waiting->forceFill(['queued_at' => now()->subHours($hours * 2)])->save();
    // The upload is stored a moment before its run is written.
    $its = stashedUpload('its.zip', $hours * 2 + (ImportUploads::STASHED_BEFORE_RUN_SECONDS / 2) / 3600);
    $later = stashedUpload('later.zip', $hours * 2 - 0.1);
    $before = stashedUpload('before.zip', $hours * 2 + 1);

    cleanExpired();

    expect(File::exists($its))->toBeTrue()
        ->and(File::exists($later))->toBeTrue()
        ->and(File::exists($before))->toBeFalse();
});

test('a finished import keeps nothing back', function () {
    Storage::fake('local');
    $hours = config()->integer('tracker.retention.import_uploads_hours');
    $done = TaskRun::queueTask(ImportSourceRegistry::taskName('trakt'), User::factory()->create()->id);
    $done->forceFill(['queued_at' => now()->subHours($hours * 2)])->save();
    $done->markSuccess('Done.');
    $left = stashedUpload('left.zip', $hours + 1);

    cleanExpired();

    expect(File::exists($left))->toBeFalse();
});
