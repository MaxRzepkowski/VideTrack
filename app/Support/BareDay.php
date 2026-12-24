<?php

namespace App\Support;

/**
 * A calendar day written with no hour (2026-03-01, 2026/3/1): a source that
 * dates by day alone names no moment of it ({@see Payload::day()}).
 */
final class BareDay
{
    /**
     * The year, month and day a text names alone; null for one with an hour,
     * or any other.
     *
     * @return array{int, int, int}|null
     */
    public static function parts(mixed $value): ?array
    {
        if (! is_string($value) || preg_match('#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})$#', trim($value), $parts) !== 1) {
            return null;
        }

        return [(int) $parts[1], (int) $parts[2], (int) $parts[3]];
    }

    public static function is(mixed $value): bool
    {
        return self::parts($value) !== null;
    }
}
