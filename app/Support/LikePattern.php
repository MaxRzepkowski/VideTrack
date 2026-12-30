<?php

namespace App\Support;

use Normalizer;

/**
 * A typed search term as a `like` pattern. A `%` or `_` the user typed is a
 * literal, not a wildcard: a search for "100%" must not match every title.
 * Paired with an explicit `escape` clause naming {@see ESCAPE}, because
 * neither SQLite nor Laravel assumes one.
 */
final class LikePattern
{
    public const ESCAPE = '\\';

    /** Text holding the term anywhere. */
    public static function containing(string $term): string
    {
        return '%'.self::literal($term).'%';
    }

    /** Text opening with the term. */
    public static function startingWith(string $term): string
    {
        return self::literal($term).'%';
    }

    /** Treat equivalent Unicode spellings alike, keeping accents and punctuation significant. */
    public static function fold(string $value): string
    {
        $folded = mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
        $normalized = Normalizer::normalize($folded, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $folded;
    }

    private static function literal(string $term): string
    {
        return addcslashes($term, self::ESCAPE.'%_');
    }
}
