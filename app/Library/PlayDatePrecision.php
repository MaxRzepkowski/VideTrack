<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Support\Payload;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * How much of a viewing's moment its stored date tells. A history that dates
 * by day alone (a reading log, a film diary) is kept on that day's stamp: the
 * hour is not the viewing's, and the same viewing logged elsewhere with its
 * hour is weighed against the whole day ({@see ScrobbleDedup}).
 */
enum PlayDatePrecision: string
{
    case Exact = 'exact';

    case Day = 'day';

    /**
     * The moment a date of this precision is kept at: a day on its own noon,
     * untouched by any zone ({@see Payload::day()}), whatever hour it came with.
     */
    public function stamp(CarbonImmutable $at): CarbonImmutable
    {
        return $this === self::Day ? Payload::day($at->year, $at->month, $at->day) : $at;
    }

    /**
     * The moment a reader is shown, none for an entry without a date: a day
     * starts on their calendar, for the hour it is kept at is not the viewing's.
     *
     * @return ($stamp is null ? null : CarbonImmutable)
     */
    public function shown(?CarbonInterface $stamp, UserCalendar $calendar): ?CarbonImmutable
    {
        return $this === self::Day && $stamp !== null ? StoredTime::of($calendar->startOf($stamp->toDateString())) : $stamp?->toImmutable();
    }
}
