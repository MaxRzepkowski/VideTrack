<?php

namespace App\Support;

use Collator;
use UnexpectedValueException;

/**
 * Titles in alphabetical order as the reader's language has it: a letter
 * with a diacritic stands where that language puts it, not after every Z,
 * and case does not split titles apart.
 */
final class TitleOrder
{
    /** @var array<string, Collator> one per language a request asks for */
    private static array $collators = [];

    /** What to sort a title by in a language: two keys compare as their titles do. */
    public static function key(string $title, string $locale): string
    {
        $collator = self::$collators[$locale] ??= self::collator($locale);

        return $collator->getSortKey($title) ?: throw new UnexpectedValueException('The collator gave no sort key.');
    }

    /**
     * The names in the reader's order.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function sorted(array $names, string $locale): array
    {
        usort($names, fn (string $a, string $b): int => self::key($a, $locale) <=> self::key($b, $locale));

        return $names;
    }

    private static function collator(string $locale): Collator
    {
        $collator = new Collator($locale);
        // Letters and their accents decide, not case; "Part 2" before "Part 10".
        $collator->setStrength(Collator::SECONDARY);
        $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);

        return $collator;
    }
}
