<?php

namespace App\Tasks\Maintenance;

use Cron\CronExpression;
use Illuminate\Support\Carbon;

/**
 * When the maintenance checks run: each check names one window, and a window
 * runs its checks one after another.
 */
enum MaintenanceWindow: string
{
    case Frequent = 'frequent';
    case Nightly = 'nightly';
    case Backup = 'backup';
    case Weekly = 'weekly';

    public function cron(): string
    {
        return match ($this) {
            // Off the round minutes the hourly digest and the trending
            // prefetch take.
            self::Frequent => '7-59/15 * * * *',
            // Clear of the night's catalog work.
            self::Nightly => '30 2 * * *',
            // After the night's clean-up and, on Sundays, the compacting (2:00),
            // so the copy is of a tidy file; before the catalog refresh (4:00).
            // A queued run of its own, with its own time limit: a large database
            // takes none of the time the night's other checks have.
            self::Backup => '0 3 * * *',
            self::Weekly => '0 2 * * 0',
        };
    }

    /** A translation key: how often the window runs. */
    public function frequency(): string
    {
        return match ($this) {
            self::Frequent => 'tasks.every_15_minutes',
            self::Nightly, self::Backup => 'common.daily',
            self::Weekly => 'tasks.weekly',
        };
    }

    /** The most recent time the window was due on or before $now. */
    public function previousRunAt(Carbon $now): Carbon
    {
        return Carbon::instance((new CronExpression($this->cron()))->getPreviousRunDate($now, allowCurrentDate: true));
    }
}
