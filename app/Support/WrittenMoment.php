<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A moment written as text that names its whole day, with an hour. Carbon
 * fills in what a text leaves out from the clock ("2019" is 20:19 today to
 * it, "a" a military zone), so only the ways of writing listed here reach it
 * ({@see Payload::instant()}).
 */
final class WrittenMoment
{
    private const WAYS = [
        // ISO 8601, a database column.
        '#^\d{4}([-/])\d{1,2}\1\d{1,2}[T ]\d{1,2}:\d{2}#',
        // ISO 8601 without separators: 20261224T200000Z.
        '/^\d{8}T\d{4}/',
        // RFC 2822, its weekday aside: 24 Dec 2026 20:00:00 +0000.
        '/^\d{1,2} [a-z]{3,9} \d{4} \d{1,2}:\d{2}/i',
        // What the `date` command prints, its weekday aside: Dec 24 20:00:00 UTC 2026.
        '/^[a-z]{3} {1,2}\d{1,2} \d{2}:\d{2}:\d{2} (?:\S+ )?\d{4}$/i',
    ];

    /** Seconds since the epoch the way `date` takes them: @1700000000. */
    private const EPOCH = '/^@(\d+)$/';

    /** It adds nothing to a date, and a wrong one would move it. */
    private const WEEKDAY = '/^(?:mon|tue|wed|thu|fri|sat|sun)[a-z]*,? +/i';

    /** The moment, one without a zone read in `$zone`; null for a text that does not name one. */
    public static function read(string $text, ?string $zone): ?CarbonImmutable
    {
        if (preg_match(self::EPOCH, $text, $epoch) === 1) {
            return Payload::epochSeconds($epoch[1]);
        }

        $text = (string) preg_replace(self::WEEKDAY, '', $text);

        if (! self::namesItsDay($text)) {
            return null;
        }

        try {
            return StoredTime::of(CarbonImmutable::parse($text, $zone));
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** Whether the text is written in a way listed, its day is on the calendar and no word moves it ("+1 day"). */
    private static function namesItsDay(string $text): bool
    {
        if (! array_any(self::WAYS, fn (string $way): bool => preg_match($way, $text) === 1)) {
            return false;
        }

        $read = date_parse($text);

        return ! isset($read['relative'])
            && checkdate(Numbers::int($read['month']) ?? 0, Numbers::int($read['day']) ?? 0, Numbers::int($read['year']) ?? 0);
    }
}
