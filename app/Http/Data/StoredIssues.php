<?php

namespace App\Http\Data;

use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\TitleDetails;
use App\Catalog\ItemMetadata;
use App\Catalog\MediaItemSummaries;
use App\Models\MediaItem;

/** A local reading order shared by the series page and its issue pages. */
final readonly class StoredIssues
{
    /**
     * @param  list<IssueEntry>  $index
     * @param  list<MediaItem>  $items
     */
    public function __construct(
        public MediaSummary $comic,
        public array $index,
        private array $items,
    ) {}

    /** @return list<IssueEntry> Only substitute the stored order for one of the same size. */
    public function indexFor(TitleDetails $title): array
    {
        // During an outage, even a withdrawn issue's remaining neighbours are useful.
        if ($title->fromLibrary) {
            return $this->index;
        }
        if (count($this->index) !== $title->details->summary->progressTotal) {
            return [];
        }
        foreach ($this->items as $offset => $item) {
            if ($item->number !== $offset + 1) {
                return [];
            }
        }

        return $this->index;
    }

    /** @return list<MediaSummary> */
    public function cards(int $offset, int $limit): array
    {
        return array_map(
            fn (MediaItem $issue): MediaSummary => MediaItemSummaries::summary($issue, ItemMetadata::issuePublication($issue)->details()),
            array_slice($this->items, $offset, $limit),
        );
    }
}
