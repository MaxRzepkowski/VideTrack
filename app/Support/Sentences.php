<?php

namespace App\Support;

/** Whole sentences read one after another, joined the way the language joins them. */
final class Sentences
{
    /** @param  non-empty-list<string>  $sentences */
    public static function joined(array $sentences, ?string $locale = null): string
    {
        return array_reduce(
            array_slice($sentences, 1),
            fn (string $first, string $second): string => __('common.two_sentences', ['first' => $first, 'second' => $second], $locale),
            $sentences[0],
        );
    }
}
