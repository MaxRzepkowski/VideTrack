<?php

namespace App\Catalog\Creators;

/**
 * Whether a credit is the person appearing as themselves rather than playing
 * someone: a documentary or a talk show is not their work. One rule for the
 * bell on a followed person and the shelves of their work.
 */
final class SelfAppearance
{
    /**
     * Localized phrasings of "as themselves", per UI language — TMDB serves
     * the character name in the viewer's locale, so an English-only "Self"
     * check would leak documentaries and talk shows through on other locales.
     * English is the pronoun pattern in is(), which every locale
     * also gets (untranslated credits stay English). A new UI language needs
     * its entry here; a test holds the list to the supported locales. Stored
     * lowercased; matched as substrings against the normalized role. A language
     * whose words run together leaves this empty and names whole roles in
     * SELF_ROLES instead: a phrase inside one could sit inside another word
     * (本人 in 日本人, "Japanese"; 자신 in 자신감, "confidence").
     *
     * @var array<string, list<string>>
     */
    public const SELF_ROLE_PHRASES = [
        'en' => [],
        'pl' => [
            'we własnej osobie',
            'własnej osobie',
            'samego siebie',
            'sama siebie',
            'siebie samego',
            'on sam',
            'ona sama',
        ],
        'de' => [
            'sich selbst',
            'er selbst',
            'sie selbst',
        ],
        'fr' => [
            'lui-même',
            'elle-même',
            'soi-même',
            'eux-mêmes',
            'elles-mêmes',
        ],
        'es' => [
            'él mismo',
            'ella misma',
            'sí mismo',
            'sí misma',
            'ellos mismos',
        ],
        'pt_BR' => [
            'ele mesmo',
            'ela mesma',
            'si mesmo',
            'si mesma',
            'ele próprio',
            'ela própria',
            'eles mesmos',
        ],
        'it' => [
            'se stesso',
            'se stessa',
            'sé stesso',
            'sé stessa',
            'lui stesso',
            'lei stessa',
            'se stessi',
        ],
        'nl' => [
            'zichzelf',
            'hemzelf',
            'haarzelf',
        ],
        'uk' => [
            'самого себе',
            'саму себе',
            'самої себе',
            'себе самого',
            'себе саму',
            'самих себе',
        ],
        'cs' => [
            'sám sebe',
            'sama sebe',
            'sebe sama',
            'sebe samu',
            'sami sebe',
            'sám za sebe',
        ],
        'sv' => [
            'sig själv',
            'han själv',
            'hon själv',
            'sig själva',
        ],
        'ru' => [
            'самого себя',
            'саму себя',
            'самой себя',
            'себя самого',
            'себя саму',
            'самих себя',
        ],
        'zh_CN' => [],
        'ja' => [],
        'ko' => [],
    ];

    /**
     * Whole roles that mean "as themselves" in a language whose words run
     * together, matched against the normalized role without a trailing
     * parenthesis ("本人（声）" is 本人 voicing).
     *
     * @var array<string, list<string>>
     */
    public const SELF_ROLES = [
        'zh_CN' => ['本人', '自己', '他自己', '她自己'],
        'ja' => ['本人', '本人役', '自分自身', '自身'],
        'ko' => ['본인', '본인 역', '자기 자신', '자신'],
    ];

    /**
     * Whether a credit is the person appearing AS THEMSELVES rather than a
     * character. Three ways it shows up: the English "self" pronoun family
     * (Self, Himself, Herself, Themselves…), case-insensitive and bounded so
     * "Selfish"/"Selfie" are spared; a localized phrasing; or the role being
     * the person's own name or a known alias (TMDB crediting "Matthew
     * McConaughey" instead of "Self"), tolerating a trailing "(voice)".
     *
     * @param  list<string>  $names
     */
    public static function is(?string $role, array $names, string $locale): bool
    {
        $normalized = self::normalize((string) $role);

        if ($normalized === '') {
            return false;
        }

        if (preg_match('/(?<![a-z])(?:one|my|your|him|her|it|them|our)?sel(?:f|ves)(?![a-z])/i', $normalized) === 1) {
            return true;
        }

        foreach (self::SELF_ROLE_PHRASES[$locale] ?? [] as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        if (in_array(self::withoutTrailingNote($normalized), self::SELF_ROLES[$locale] ?? [], true)) {
            return true;
        }

        foreach ($names as $name) {
            $name = self::normalize($name);

            if ($name === '') {
                continue;
            }

            // Exact stage name, or the full multi-word name embedded in a
            // decorated role ("Matthew McConaughey (voice)"). A single-word
            // alias is only trusted on an exact match, never as a substring.
            if ($normalized === $name || (str_contains($name, ' ') && str_contains($normalized, $name))) {
                return true;
            }
        }

        return false;
    }

    /** The role without a trailing parenthesis: "本人（声）" is 本人 voicing. */
    private static function withoutTrailingNote(string $role): string
    {
        return (string) preg_replace('/\s*[(（][^()（）]*[)）]$/u', '', $role);
    }

    private static function normalize(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($value)));
    }
}
