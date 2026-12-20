<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An episode's broadcast time belongs to its air date: within a day of it in
 * UTC, the most a broadcaster's zone moves it. A time stored from a schedule
 * that numbers seasons its own way, or kept after the air date moved, sits on
 * another day; the calendar, feeds and countdowns then show an hour of
 * another episode. Such times go; the next air-schedule pass sets the ones
 * that belong. Times are stored on the instance's clock.
 *
 * `down()` leaves them cleared: they were another day's.
 */
return new class extends Migration
{
    private const DAY_DRIFT = 1;

    private const BATCH = 1000;

    public function up(): void
    {
        DB::table('media_items')
            ->where('type', 'episode')
            ->whereNotNull('release_time')
            ->select(['id', 'release_date', 'release_time'])
            ->chunkById(self::BATCH, function ($episodes): void {
                $stray = [];

                foreach ($episodes as $episode) {
                    if (! $this->belongs($episode->release_time, $episode->release_date)) {
                        $stray[] = $episode->id;
                    }
                }

                if ($stray !== []) {
                    DB::table('media_items')->whereIn('id', $stray)->update(['release_time' => null]);
                }
            });
    }

    public function down(): void {}

    private function belongs(mixed $releaseTime, mixed $releaseDate): bool
    {
        if (! is_string($releaseTime) || ! is_string($releaseDate)) {
            return false;
        }

        $day = CarbonImmutable::parse($releaseTime, date_default_timezone_get())->utc();
        $airDate = substr($releaseDate, 0, 10);

        foreach (range(-self::DAY_DRIFT, self::DAY_DRIFT) as $offset) {
            if ($day->addDays($offset)->toDateString() === $airDate) {
                return true;
            }
        }

        return false;
    }
};
