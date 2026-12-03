<?php

use App\Models\MaintenanceCheckState;
use App\Tasks\Maintenance\Checks\SqliteUpkeep;
use Illuminate\Database\Migrations\Migration;

test('the result kept under the new-version code goes, and every other check keeps its own', function () {
    MaintenanceCheckState::factory()->create(['code' => 'new-version']);
    $kept = MaintenanceCheckState::factory()->create(['code' => SqliteUpkeep::CODE]);

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_03_000001_remove_the_new_version_check_result.php');
    $migration->up();

    expect(MaintenanceCheckState::query()->pluck('code')->all())->toBe([$kept->code]);
});
