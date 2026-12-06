<?php

namespace App\Library;

use App\Support\Payload;
use Carbon\CarbonImmutable;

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
}
