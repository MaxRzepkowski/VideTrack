<?php

namespace App\Support;

/**
 * Rows of a CSV file the app writes for a user to open. RFC 4180: a quote
 * inside a field is doubled and nothing else escapes. A cell a spreadsheet
 * would run as a formula (starting with = + - @, a tab or a carriage return)
 * gets a leading apostrophe, so a title or a name from a user or a provider
 * cannot execute on open.
 */
final class CsvWriter
{
    /** PHP's default backslash would read `…\"` at the end of a field as an escaped quote. */
    private const NO_ESCAPE = '';

    /**
     * @param  resource  $out
     * @param  list<string|int|null>  $cells
     */
    public static function row($out, array $cells): void
    {
        fputcsv($out, array_map(self::neutralizeFormula(...), $cells), escape: self::NO_ESCAPE);
    }

    private static function neutralizeFormula(string|int|null $value): string|int|null
    {
        if (is_string($value) && $value !== '' && str_contains("=+-@\t\r", $value[0])) {
            return "'".$value;
        }

        return $value;
    }
}
