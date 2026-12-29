<?php

use App\Actions\Media\PlanCatalogRefresh;
use App\Enums\TaskRunStatus;
use App\Jobs\RefreshCatalogBatch;
use App\Models\MaintenanceCheckState;
use App\Models\MediaItem;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Maintenance\Checks\ProviderProbe;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\MaintenanceWindow;
use App\Tasks\TaskName;
use Illuminate\Support\Facades\Http;

test('one health line and one probe cover both volumes and issues', function () {
    enableComicsModule();
    Http::fake([
        'api.themoviedb.org/*' => Http::response(['id' => 1]),
        '*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 796]]),
    ]);

    app(MaintenanceChecks::class)->queueWindow(MaintenanceWindow::Frequent);
    $health = MaintenanceCheckState::query()->where('code', ProviderProbe::CODE)->sole();
    $comics = collect(CheckLine::listFromStored($health->result))->where('subject', 'comicvine');

    expect($health->status)->toBe(TaskRunStatus::Success)
        ->and($health->error)->toBeNull()
        ->and($comics->sole()->level)->toBe(CheckLevel::Ok);
    Http::assertSentCount(2);
});

test('a volume rate limit pauses the whole provider and leaves its issues alone', function () {
    enableComicsModule();
    $user = User::factory()->create();
    foreach ([1, 2] as $position) {
        $series = MediaItem::factory()->comic()->create();
        $user->watchlist()->items()->create(['media_item_id' => $series->id, 'position' => $position]);
        MediaItem::factory()->comic()->create([
            'type' => 'issue', 'parent_id' => $series->id, 'number' => 1,
            'provider_ref' => $series->provider_ref.':101', 'metadata' => ['issueNumber' => '0'],
        ]);
    }

    Http::fake(['*/volume/*' => Http::response(['status_code' => 107])]);
    $run = TaskRun::queueTask(TaskName::RefreshCatalog->value);
    $run->markStarted();
    $batch = new RefreshCatalogBatch($run, app(PlanCatalogRefresh::class)->execute());
    app()->call([$batch, 'handle']);

    expect($batch->handOver()?->delay)->toBe(3600)
        ->and($run->refresh()->status)->toBe(TaskRunStatus::Started)
        ->and($run->summary)->toContain('until ComicVine may be asked again')
        ->and(MediaItem::query()->where('type', 'issue')->whereNull('gone_at')->count())->toBe(2);
    Http::assertSentCount(1);
});
