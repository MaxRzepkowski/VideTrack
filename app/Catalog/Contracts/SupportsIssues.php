<?php

namespace App\Catalog\Contracts;

use App\Catalog\Data\CharacterPortrait;
use App\Catalog\Data\ComicCharacter;
use App\Catalog\Data\IssueCredit;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaSummary;

interface SupportsIssues
{
    /** @return list<IssueEntry> The lightweight index, in reading order. */
    public function issueIndex(string $ref): array;

    /**
     * @param  list<IssueEntry>  $entries  The visible range.
     * @return list<MediaSummary>
     */
    public function issueCards(string $ref, array $entries): array;

    /**
     * @param  list<IssueEntry>  $entries  Every requested row must be present for a bulk decision.
     * @return list<MediaSummary>
     */
    public function completeIssueCards(string $ref, array $entries): array;

    /** @return list<IssueEntry> The cached index with known release dates and artwork, without contacting the provider. */
    public function datedIndex(string $ref): array;

    /** Resolve an editorial link that names only the issue, without a series ref. */
    public function seriesForIssue(string $id): string;

    public function character(string $ref, int $page): ComicCharacter;

    /**
     * @param  list<IssueCredit>  $characters
     * @return array<int, CharacterPortrait> By character ID.
     */
    public function characterPortraits(array $characters, bool $justRefreshed = false): array;

    /** @return array<string, MediaSummary> One batch, using the existing character index only. */
    public function characterCards(string $ref, int $page): array;

    public function canDeferCharacterCards(): bool;

    public function issueParent(string $ref): string;
}
