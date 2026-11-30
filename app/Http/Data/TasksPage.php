<?php

namespace App\Http\Data;

use App\Tasks\Data\ScheduleEntry;
use App\Tasks\Data\TaskRunItem;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The tasks page, as rendered and as asked for again while a run is under
 * way: the viewer's recent runs and, for an admin, the recurring schedule.
 */
#[TypeScript]
final readonly class TasksPage
{
    /**
     * @param  list<TaskRunItem>  $runs
     * @param  list<ScheduleEntry>|null  $schedule  null for anyone but an admin
     */
    public function __construct(
        public array $runs,
        public bool $canClear,
        public ?array $schedule,
    ) {}
}
