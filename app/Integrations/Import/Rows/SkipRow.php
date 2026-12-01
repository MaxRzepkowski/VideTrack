<?php

namespace App\Integrations\Import\Rows;

/**
 * An entry the source already knows it cannot place — a row without an id,
 * a play without a date. Why is an `import.*` key the run words in the
 * user's language, naming the entry, never quoting it. The report tells an
 * entry whose title is unknown from one left out for another reason.
 */
final readonly class SkipRow implements ImportRow
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public function __construct(
        public string $key,
        public array $replace = [],
        /** Nothing in the entry says which title it is, or nobody knows the one it names. */
        public bool $unrecognized = false,
    ) {}

    /** @param  array<string, string|int>  $replace */
    public static function unrecognized(string $key, array $replace = []): self
    {
        return new self($key, $replace, true);
    }
}
