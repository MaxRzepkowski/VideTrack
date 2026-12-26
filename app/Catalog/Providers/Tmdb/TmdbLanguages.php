<?php

namespace App\Catalog\Providers\Tmdb;

use App\Support\Payload;

/**
 * TMDB's language codes as the tags everyone else reads: it files Cantonese,
 * and titles with no speech at all, under codes of its own.
 */
final class TmdbLanguages
{
    /** What TMDB puts where a title has no spoken language, or one without a code. */
    private const string NO_LANGUAGE = 'xx';

    public static function tag(string $code): string
    {
        return match ($code) {
            'cn' => 'yue',
            self::NO_LANGUAGE => 'zxx',
            default => $code,
        };
    }

    /** @param  array<array-key, mixed>  $data  a title's details payload */
    public static function original(array $data): ?string
    {
        $code = Payload::string($data, 'original_language');

        return $code === null ? null : self::tag($code);
    }

    /**
     * The spoken languages, for the page to name them in the reader's language.
     *
     * @param  array<array-key, mixed>  $data  a title's details payload
     * @return list<string>
     */
    public static function spoken(array $data): array
    {
        $tags = [];

        foreach (Payload::list($data['spoken_languages'] ?? null) as $entry) {
            $code = Payload::string($entry, 'iso_639_1');

            if ($code !== null && $code !== self::NO_LANGUAGE) {
                $tags[] = self::tag($code);
            }
        }

        return $tags;
    }
}
