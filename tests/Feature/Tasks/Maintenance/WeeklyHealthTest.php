<?php

use App\Models\Company;
use App\Models\MaintenanceMetric;
use App\Models\MediaItem;
use App\Models\Person;
use App\Models\TaskRun;
use App\Support\DiskSpace;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\Maintenance\Checks\HealthSnapshot;
use App\Tasks\Maintenance\Checks\OrphanSweep;
use App\Tasks\Maintenance\Health\Data\HealthGroup;
use App\Tasks\Maintenance\Health\Data\HealthRow;
use App\Tasks\Maintenance\Health\HealthMetric;
use App\Tasks\Maintenance\Health\WeeklyHealth;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\TaskName;
use Tests\Fakes\FakeDiskSpace;

beforeEach(fn () => app()->instance(DiskSpace::class, new FakeDiskSpace));

function measured(HealthMetric $metric, int $value, string $at): void
{
    MaintenanceMetric::factory()->of($metric, $value, $at)->create();
}

/** @return array<string, array<string, array{int, int|null}>> group => label => [value, change] */
function weekly(string $locale = 'en'): array
{
    app()->setLocale($locale);

    return collect(app(WeeklyHealth::class)->groups())
        ->mapWithKeys(fn (HealthGroup $group): array => [$group->title => collect($group->rows)
            ->mapWithKeys(fn (HealthRow $row): array => [$row->label => [$row->value, $row->change]])
            ->all()])
        ->all();
}

test('the night reads the instance size, and the clean-ups say how much they removed, as measures the report keeps', function () {
    FakeDiskSpace::$free = 5 * 1024 * 1024 * 1024;
    FakeDiskSpace::$used = 700 * 1024 * 1024;
    MediaItem::factory()->movie()->count(2)->create();
    Person::factory()->count(3)->create();
    Company::factory()->create();
    TaskRun::factory()->create(['created_at' => now()->subYear()]);

    app(MaintenanceChecks::class)->perform('run-1', [OrphanSweep::CODE, ExpiredDataCleanup::CODE, HealthSnapshot::CODE]);

    $kept = MaintenanceMetric::query()->get()->mapWithKeys(fn (MaintenanceMetric $metric): array => [$metric->code->value => $metric->value])->all();

    expect($kept)->toMatchArray([
        'instance_bytes' => 700 * 1024 * 1024,
        'disk_free_bytes' => 5 * 1024 * 1024 * 1024,
        'titles' => 2,
        'people' => 3,
        'companies' => 1,
        'expired_removed' => 1,
        'orphans_removed' => 0,
    ])->and(MaintenanceMetric::query()->pluck('recorded_at')->unique())->toHaveCount(1);
});

test('a size reads against its reading a week before, a night a few minutes short of the week still counting', function () {
    measured(HealthMetric::DatabaseBytes, 100 * 1024 * 1024, '2026-10-03 02:40:00');
    measured(HealthMetric::DatabaseBytes, 105 * 1024 * 1024, '2026-10-06 02:30:00');
    measured(HealthMetric::DatabaseBytes, 112 * 1024 * 1024, '2026-10-10 02:31:00');
    measured(HealthMetric::DiskFreeBytes, 32 * 1024 * 1024 * 1024, '2026-10-03 02:40:00');
    measured(HealthMetric::DiskFreeBytes, (int) (31.4 * 1024 * 1024 * 1024), '2026-10-10 02:31:00');
    measured(HealthMetric::Titles, 1200, '2026-10-10 02:31:00');

    $report = weekly();

    expect($report['Database and disk'])->toBe([
        'Database' => [112 * 1024 * 1024, 12 * 1024 * 1024],
        'Free disk space' => [(int) (31.4 * 1024 * 1024 * 1024), (int) (31.4 * 1024 * 1024 * 1024) - 32 * 1024 * 1024 * 1024],
    ])
        // Nothing a week old: the count alone.
        ->and($report['Catalog'])->toBe(['Titles' => [1200, null]])
        ->and(array_keys(weekly('pl')))->toBe(['Baza i dysk', 'Katalog', 'Zadania']);
});

test('a size that did not move says so', function () {
    measured(HealthMetric::People, 40, '2026-10-03 02:30:00');
    measured(HealthMetric::People, 40, '2026-10-10 02:30:00');

    expect(weekly()['Catalog']['People'])->toBe([40, 0]);
});

test('what the clean-ups removed is added up over the week and set against the week before', function () {
    foreach (['2026-09-30 02:30:00' => 5, '2026-10-02 02:30:00' => 10, '2026-10-05 02:30:00' => 20, '2026-10-09 02:30:00' => 30] as $at => $removed) {
        measured(HealthMetric::ExpiredRemoved, $removed, $at);
    }

    measured(HealthMetric::OrphansRemoved, 3, '2026-10-09 02:30:00');

    expect(weekly()['Clean-up'])->toBe([
        'Expired data removed' => [50, 35],
        'Unused catalog entries removed' => [3, null],
    ]);
});

test('the tasks part counts the runs that failed this week and times the nightly refresh against a week before', function () {
    TaskRun::factory()->failed()->took('2026-10-08 10:00:00', 1)->create(['name' => TaskName::AutoImport->value]);
    TaskRun::factory()->failed()->took('2026-10-09 10:00:00', 1)->create(['name' => TaskName::AutoImport->value]);
    TaskRun::factory()->failed()->took('2026-10-01 10:00:00', 1)->create(['name' => TaskName::AutoImport->value]);
    TaskRun::factory()->took('2026-10-03 04:00:00', 10)->create();
    TaskRun::factory()->took('2026-10-10 04:00:00', 14)->create();

    expect(weekly()['Tasks'])->toBe([
        'Failed runs this week' => [2, 1],
        'Nightly catalog refresh' => [14, 4],
    ]);
});

test('a part with nothing measured yet is left out', function () {
    $titles = array_keys(weekly());

    expect($titles)->toBe(['Tasks']);
});
