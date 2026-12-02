<?php

namespace App\Models;

use App\Tasks\Maintenance\Health\HealthMetric;
use Database\Factories\MaintenanceMetricFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One measure a maintenance check took: what it measured and when.
 *
 * @property int $id
 * @property HealthMetric $code
 * @property int $value
 * @property Carbon $recorded_at
 */
class MaintenanceMetric extends Model
{
    /** @use HasFactory<MaintenanceMetricFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'code' => HealthMetric::class,
            'value' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }
}
