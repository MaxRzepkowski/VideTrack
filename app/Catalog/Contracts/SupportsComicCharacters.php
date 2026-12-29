<?php

namespace App\Catalog\Contracts;

use App\Catalog\Data\CharacterPortrait;
use App\Catalog\Data\ComicCharacter;
use App\Catalog\Data\IssueCredit;
use App\Catalog\Data\MediaSummary;

interface SupportsComicCharacters
{
    public function character(string $ref, int $page): ComicCharacter;

    /**
     * @param  list<IssueCredit>  $characters
     * @return array<int, CharacterPortrait> By character ID.
     */
    public function characterPortraits(array $characters): array;

    /** @return array<string, MediaSummary> One batch, using the existing character index only. */
    public function characterCards(string $ref, int $page): array;

    public function sharesCharacterIndex(): bool;
}
