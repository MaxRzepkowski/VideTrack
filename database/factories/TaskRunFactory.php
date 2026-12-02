<?php

namespace Database\Factories;

use App\Enums\TaskRunStatus;
use App\Models\TaskRun;
use App\Tasks\TaskName;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A run of the nightly catalog refresh that went well, a few minutes long;
 * `failed()` for one that broke.
 *
 * @extends Factory<TaskRun>
 */
class TaskRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => TaskName::RefreshCatalog->value,
            'status' => TaskRunStatus::Success,
            'queued_at' => now()->subMinutes(10),
            'started_at' => now()->subMinutes(10),
            'finished_at' => now(),
        ];
    }

    public function failed(): static
    {
        return $this->state(['status' => TaskRunStatus::Failure]);
    }

    /** Queued at `$at`, started at once and done `$minutes` later. */
    public function took(string $at, int $minutes): static
    {
        return $this->state(fn (): array => [
            'queued_at' => $at,
            'started_at' => $at,
            'finished_at' => now()->parse($at)->addMinutes($minutes),
        ]);
    }
}
