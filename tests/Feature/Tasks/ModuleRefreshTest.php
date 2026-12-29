<?php

use App\Actions\Media\PlanCatalogRefresh;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Enums\TaskRunStatus;
use App\Jobs\RefreshCatalogBatch;
use App\Models\TaskRun;
use App\Tasks\CatalogRefresh\RefreshQueue;
use App\Tasks\TaskName;

test('a queued refresh can finish after the comics module is switched off', function () {
    enableComicsModule();
    app()->forgetInstance(MediaTypeRegistry::class);
    app()->forgetInstance(ProviderRegistry::class);
    app(RefreshQueue::class)->markChanged([], [
        ['provider' => 'comicvine', 'type' => 'comic', 'checked_until' => now()->subDay()],
    ]);
    $run = TaskRun::queueTask(TaskName::RefreshCatalog->value);
    $run->markStarted();
    $tally = app(PlanCatalogRefresh::class)->execute();
    expect($tally->measuredTypes)->toContain('comic');
    $batch = new RefreshCatalogBatch($run, $tally);

    // The restarted worker builds new registries, as in Settings/TrackingTest.
    config(['tracker.comicvine.api_key' => null]);
    app()->forgetInstance(MediaTypeRegistry::class);
    app()->forgetInstance(ProviderRegistry::class);
    expect(app(MediaTypeRegistry::class)->has('comic'))->toBeFalse();

    app()->call([$batch, 'handle']);
    expect($run->refresh()->status)->toBe(TaskRunStatus::Success)
        ->and($run->summary)->toContain('comic');

    enableComicsModule();
    app()->forgetInstance(MediaTypeRegistry::class);
    app()->forgetInstance(ProviderRegistry::class);
    expect(app(MediaTypeRegistry::class)->has('comic'))->toBeTrue();
});
