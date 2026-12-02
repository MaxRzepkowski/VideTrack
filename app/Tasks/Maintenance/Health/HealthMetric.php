<?php

namespace App\Tasks\Maintenance\Health;

/** What the maintenance checks measure for the weekly report on the instance. */
enum HealthMetric: string
{
    case DatabaseBytes = 'database_bytes';
    /** The instance's data and its storage together: the database, its backups, avatars, exports, caches. */
    case InstanceBytes = 'instance_bytes';
    case DiskFreeBytes = 'disk_free_bytes';
    case Titles = 'titles';
    case People = 'people';
    case Companies = 'companies';
    case ExpiredRemoved = 'expired_removed';
    case OrphansRemoved = 'orphans_removed';

    public function reading(): MetricReading
    {
        return match ($this) {
            self::ExpiredRemoved, self::OrphansRemoved => MetricReading::Flow,
            default => MetricReading::Level,
        };
    }

    public function unit(): HealthUnit
    {
        return match ($this) {
            self::DatabaseBytes, self::InstanceBytes, self::DiskFreeBytes => HealthUnit::Bytes,
            default => HealthUnit::Count,
        };
    }

    /** A translation key: what the report calls it. */
    public function label(): string
    {
        return match ($this) {
            self::DatabaseBytes => 'tasks.health_database_size',
            self::InstanceBytes => 'tasks.health_used_by_instance',
            self::DiskFreeBytes => 'tasks.health_free_disk_space',
            self::Titles => 'tasks.health_titles',
            self::People => 'tasks.health_people',
            self::Companies => 'tasks.health_companies',
            self::ExpiredRemoved => 'tasks.health_expired_removed',
            self::OrphansRemoved => 'tasks.health_orphans_removed',
        };
    }
}
