<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsIssues;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\IssuePage;
use App\Catalog\Data\TitleDetails;
use App\Http\Data\IssueRange;

final readonly class ResolveIssuePage
{
    private const PAGE_SIZE = 20;

    public function __construct(private ResolveStoredIssues $stored) {}

    public function execute(SupportsIssues $provider, TitleDetails $title, int $page, string $number, string $id): IssueRange
    {
        $comic = $title->details->summary;
        $ref = $comic->ref;
        $entries = $title->fromLibrary ? [] : $provider->issueIndex($ref);
        $stored = $entries === [] ? $this->stored->execute($comic->type, $ref) : null;
        if ($stored !== null) {
            $entries = $stored->indexFor($title);
        }
        if ($entries === []) {
            return new IssueRange(null, []);
        }

        $selected = null;
        $pages = (int) ceil(count($entries) / self::PAGE_SIZE);
        if ($number !== '' || $id !== '') {
            foreach ($entries as $position => $entry) {
                if ($id !== '' ? $entry->id === $id : IssueEntry::matchesNumber($entry->number, $number)) {
                    $page = intdiv($position, self::PAGE_SIZE) + 1;
                    $selected = $ref.':'.$entry->id;
                    break;
                }
            }
        }

        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $cards = $stored?->cards($offset, self::PAGE_SIZE)
            ?? $provider->issueCards($ref, array_slice($entries, $offset, self::PAGE_SIZE));
        $missing = $selected === null && ($number !== '' || $id !== '');

        return new IssueRange(
            new IssuePage($cards, $page, $pages, $selected, $missing),
            // Fetching covers also fills in dates for the rest of the batch.
            $stored->index ?? $provider->datedIndex($ref),
        );
    }
}
