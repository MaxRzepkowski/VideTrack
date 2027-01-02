<?php

namespace App\Library;

/**
 * What the first entry in a title, made on a later part, does with the
 * released parts before it: nothing, as a rule. Someone logging a show from
 * half way marks them watched along with it; a reader opening a comic at a
 * later issue skips them.
 */
final readonly class EarlierParts
{
    private function __construct(
        public bool $marked,
        /** How many issues the reader agreed to skip; another number by now skips none. */
        public int $skipped,
    ) {}

    public static function leave(): self
    {
        return new self(false, 0);
    }

    public static function mark(): self
    {
        return new self(true, 0);
    }

    public static function skip(int $count): self
    {
        return new self(false, $count);
    }
}
