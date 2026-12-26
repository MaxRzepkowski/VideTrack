<?php

use App\Enums\TaskRunStatus;
use App\Integrations\Connections\ConnectionRegistry;
use App\Integrations\Connections\ConnectionStatus;
use App\Integrations\Import\DueAutoImports;
use App\Integrations\Import\ImportSourceRegistry;
use App\Jobs\Middleware\OneRunAtATime;
use App\Jobs\QueueAutoImports;
use App\Jobs\RunImport;
use App\Models\ServiceConnection;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\RunFailure;
use App\Tasks\ScheduledTasks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeConnectionImportSource;
use Tests\Fakes\FakeDeviceService;

beforeEach(function () {
    app(ConnectionRegistry::class)->register(FakeDeviceService::CODE, FakeDeviceService::class);
    app(ImportSourceRegistry::class)->register(FakeConnectionImportSource::CODE, FakeConnectionImportSource::class);
});

function autoConnection(array $attributes = []): ServiceConnection
{
    return ServiceConnection::factory()->create([
        'user_id' => User::factory()->create()->id,
        'service' => FakeDeviceService::CODE,
        'credentials' => ['access_token' => 'x'],
        'status' => ConnectionStatus::Active,
        'auto_import' => true,
        ...$attributes,
    ]);
}

/**
 * @return list<int> the connection ids an auto-import pass queued runs for
 */
function runAutoImport(): array
{
    Queue::fake();

    $taskRun = TaskRun::queueTask('auto-import');
    app()->call([new QueueAutoImports($taskRun), 'handle']);

    return Queue::pushed(RunImport::class)
        ->map(fn (RunImport $job) => (fn () => $this->input)->call($job)->connectionId)
        ->values()
        ->all();
}

test('auto-import looks for due connections every quarter hour', function () {
    $task = collect(ScheduledTasks::all())->firstWhere('name', 'auto-import');

    expect($task)->not->toBeNull()
        ->and($task->cron)->toBe('*/15 * * * *')
        ->and($task->frequency)->toBe('tasks.every_15_minutes');
});

test('a quarter-hour source is due at every check, an hourly one keeps its hour', function (int $pace, bool $due) {
    FakeConnectionImportSource::$autoImportMinutes = $pace;
    $connection = autoConnection(['last_imported_at' => now()->subMinutes(14)]);

    expect(runAutoImport())->toBe($due ? [$connection->id] : []);
})->with([
    'every quarter hour' => [15, true],
    'hourly' => [60, false],
]);

test('a due connection with auto-import on gets a run', function () {
    $never = autoConnection();
    $due = autoConnection(['last_imported_at' => now()->subHours(2)]);

    expect(runAutoImport())->toEqualCanonicalizing([$never->id, $due->id])
        ->and(TaskRun::query()->where('name', 'auto-import')->sole()->summary)->toBe(__('tasks.summary_auto_imports', ['count' => 2]));
});

test('the source sets the pace', function () {
    // The fake source runs hourly; a few minutes of slack keep it on the hour.
    $recent = autoConnection(['last_imported_at' => now()->subMinutes(20)]);
    $almost = autoConnection(['last_imported_at' => now()->subMinutes(57)]);

    expect(runAutoImport())->toBe([$almost->id]);
});

test('switched off, expired or already running connections are left alone', function () {
    autoConnection(['auto_import' => false]);
    autoConnection(['status' => ConnectionStatus::Expired]);
    $busy = autoConnection();
    TaskRun::query()->create([
        'user_id' => $busy->user_id,
        'name' => 'import-'.FakeConnectionImportSource::CODE,
        'status' => TaskRunStatus::Started,
        'queued_at' => now(),
    ]);

    expect(runAutoImport())->toBe([]);
});

test('a run a killed worker left started does not block the connection for good', function () {
    $stuck = autoConnection();
    TaskRun::query()->create([
        'user_id' => $stuck->user_id,
        'name' => 'import-'.FakeConnectionImportSource::CODE,
        'status' => TaskRunStatus::Started,
        'queued_at' => now()->subSeconds(2 * RunImport::TIMEOUT_SECONDS + 60),
    ]);

    expect(runAutoImport())->toBe([$stuck->id]);
});

test('finding the due connections costs the same whether one or many wait', function () {
    $due = app(DueAutoImports::class);
    $source = app(ImportSourceRegistry::class)->get(FakeConnectionImportSource::CODE);
    $queries = function () use ($due, $source): int {
        DB::flushQueryLog();
        $due->of($source);

        return count(DB::getQueryLog());
    };

    DB::enableQueryLog();
    autoConnection();
    $one = $queries();
    autoConnection();
    autoConnection();

    expect($queries())->toBe($one);
});

test('only a run of the same import by the same user holds a connection back', function (Closure $run) {
    $connection = autoConnection();
    TaskRun::factory()->create(['status' => TaskRunStatus::Started, 'queued_at' => now(), 'finished_at' => null, ...$run($connection)]);

    expect(runAutoImport())->toBe([$connection->id]);
})->with([
    'a run nobody owns' => [fn (ServiceConnection $connection): array => ['user_id' => null, 'name' => ImportSourceRegistry::taskName(FakeConnectionImportSource::CODE)]],
    'their import from elsewhere' => [fn (ServiceConnection $connection): array => ['user_id' => $connection->user_id, 'name' => ImportSourceRegistry::taskName('elsewhere')]],
]);

test('a task job keeps one run per task and user, and a failure closes its row', function () {
    $taskRun = TaskRun::queueTask('auto-import');
    $job = new QueueAutoImports($taskRun);

    $overlap = $job->middleware()[0];

    expect($overlap)->toBeInstanceOf(OneRunAtATime::class)
        ->and($overlap->key)->toBe('auto-import:')
        ->and($overlap->expiresAfterSeconds)->toBe($job->timeout);

    $job->failed(new RuntimeException('worker died'));

    expect($taskRun->refresh()->status)->toBe(TaskRunStatus::Failure)
        ->and($taskRun->summary)->toBe(__(RunFailure::UNEXPECTED));
});

test('the real paces: Simkl daily, Tracearr hourly', function () {
    $sources = app(ImportSourceRegistry::class);

    expect($sources->get('simkl')->autoImportMinutes())->toBe(1440)
        ->and($sources->get('tracearr')->autoImportMinutes())->toBe(60);
});
