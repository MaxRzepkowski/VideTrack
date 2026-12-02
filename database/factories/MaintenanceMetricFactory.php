<?php

namespace Database\Factories;

use App\Models\MaintenanceMetric;
use App\Tasks\Maintenance\Health\HealthMetric;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A count of titles read just now; `of()` for another measure at another moment.
 *
 * @extends Factory<MaintenanceMetric>
 */
class MaintenanceMetricFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => HealthMetric::Titles,
            'value' => fake()->numberBetween(0, 5000),
            'recorded_at' => now(),
        ];
    }

    public function of(HealthMetric $metric, int $value, string $at): static
    {
        return $this->state(['code' => $metric, 'value' => $value, 'recorded_at' => $at]);
    }
}
