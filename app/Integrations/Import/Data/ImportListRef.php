<?php

namespace App\Integrations\Import\Data;

/**
 * The list a row belongs to: the watchlist for its system key, otherwise the
 * user's custom list of that title — created when missing, left untouched
 * when present. A source that can hold two lists of one title (a backup)
 * numbers them, and the n-th is the user's n-th list of that title.
 */
final readonly class ImportListRef
{
    public function __construct(
        public string $title,
        public ?string $systemKey = null,
        public ?string $description = null,
        public bool $isPublic = false,
        /** Which list of this title in the source it is, counting from 1. */
        public int $occurrence = 1,
    ) {}

    /** Identity within one run — the same list is looked up once. */
    public function key(): string
    {
        return $this->systemKey ?? "custom:{$this->title}#{$this->occurrence}";
    }
}
