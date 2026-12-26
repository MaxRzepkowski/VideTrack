<?php

namespace App\Support;

use Locale;

/**
 * Languages and countries by name in the reader's language, from their codes.
 * Null where there is no name for the code, so the caller can fall back to
 * what the provider calls it.
 */
final class DisplayNames
{
    /**
     * Codes out of use, under names of our own: ICU reads each as whatever
     * took it over, and a Soviet film is not a Russian one. The pages name the
     * same codes in `lib/displayNames.ts`.
     */
    public const array FORMER_LANGUAGES = [
        'mo' => 'common.language_moldavian',
        'sh' => 'common.language_serbo_croatian',
    ];

    public const array FORMER_COUNTRIES = [
        'AN' => 'common.country_netherlands_antilles',
        'BU' => 'common.country_burma',
        'CS' => 'common.country_serbia_and_montenegro',
        'DD' => 'common.country_east_germany',
        'SU' => 'common.country_soviet_union',
        'TP' => 'common.country_east_timor',
        'XC' => 'common.country_czechoslovakia',
        'XG' => 'common.country_east_germany',
        'YU' => 'common.country_yugoslavia',
        'ZR' => 'common.country_zaire',
    ];

    /** A language tag by name: "niemiecki" for "de" in Polish. */
    public static function language(string $tag, string $locale): ?string
    {
        $former = self::FORMER_LANGUAGES[$tag] ?? null;

        return $former === null ? self::known($tag, Locale::getDisplayLanguage($tag, $locale)) : self::worded($former, $locale);
    }

    /** An ISO 3166-1 code by name: "Niemcy" for "DE" in Polish. */
    public static function country(string $code, string $locale): ?string
    {
        $former = self::FORMER_COUNTRIES[$code] ?? null;

        return $former === null ? self::known($code, Locale::getDisplayRegion("und-{$code}", $locale)) : self::worded($former, $locale);
    }

    private static function worded(string $key, string $locale): string
    {
        return __($key, [], $locale);
    }

    /** ICU answers a code it does not know with the code itself. */
    private static function known(string $code, string|false $name): ?string
    {
        return $name === false || $name === '' || $name === $code ? null : $name;
    }
}
