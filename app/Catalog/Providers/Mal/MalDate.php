<?php

namespace App\Catalog\Providers\Mal;

use App\Catalog\DatePrecision;
use App\Support\Payload;
use Carbon\CarbonImmutable;

/**
 * A date as MyAnimeList writes it, whole or in part. The API leaves out what
 * is not known ("2004", "2004-03"), the list export writes zeros for it
 * ("2004-03-00", "0000-00-00" for no date at all).
 */
final readonly class MalDate
{
    /** @param CarbonImmutable $day the first day of what is known */
    private function __construct(
        public CarbonImmutable $day,
        public DatePrecision $precision,
    ) {}

    /** Null for no date, and for a day no calendar has. */
    public static function read(mixed $value): ?self
    {
        if (! is_string($value) || preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', trim($value), $parts) !== 1) {
            return null;
        }

        $month = (int) ($parts[2] ?? 0);
        $dayOfMonth = $month === 0 ? 0 : (int) ($parts[3] ?? 0);
        $day = Payload::validDay((int) $parts[1], max($month, 1), max($dayOfMonth, 1));

        return $day === null ? null : new self($day, match (true) {
            $month === 0 => DatePrecision::Year,
            $dayOfMonth === 0 => DatePrecision::Month,
            default => DatePrecision::Day,
        });
    }
}
