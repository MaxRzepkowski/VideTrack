<?php

use App\Enums\TaskRunStatus;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\TaskName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

test('only the latest completed system window survives the upgrade', function () {
    $task = TaskName::RefreshCollections->value;
    TaskRun::queueTask($task)->markSuccess('Done');
    $this->travel(1)->week();
    $last = TaskRun::queueTask($task);
    $last->markFailure('Reported failure');
    $this->travel(1)->week();
    TaskRun::queueTask($task)->update(['status' => TaskRunStatus::Failure]);
    TaskRun::queueTask($task);
    TaskRun::queueTask($task, User::factory()->create()->id)->markSuccess('Done');

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_29_000011_remember_finished_task_windows.php');
    $migration->up();
    expect(DB::table('task_windows')->sole()->queued_at)->toBe($last->queued_at->toDateTimeString());

    $migration->down();
    expect(DB::table('task_windows')->count())->toBe(0);
});
