<?php

namespace App\Actions\Media;

use App\Catalog\Data\IssueEntry;
use App\Catalog\ItemMetadata;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleStore;
use App\Http\Data\StoredIssues;

/** Read the last complete order without refreshing the catalog on a page visit. */
final readonly class ResolveStoredIssues
{
    public function __construct(
        private TitleStore $titles,
        private MediaItemSummaries $summaries,
        private MediaTypeRegistry $types,
    ) {}

    public function execute(string $type, string $ref): ?StoredIssues
    {
        $series = $this->titles->stored($type, $ref);
        if ($series === null) {
            return null;
        }

        $comic = $this->summaries->withProgress($series);
        $items = $series->listedChildren()
            ->where('type', $this->types->get($type)->childType)
            ->where('provider', $series->provider)->get();
        $index = [];
        foreach ($items as $item) {
            $number = ItemMetadata::issueNumber($item);
            $id = $item->source_id;
            if ($number === null || $id === null || $item->provider_ref !== $ref.':'.$id) {
                return new StoredIssues($comic, [], []);
            }

            $publication = ItemMetadata::issuePublication($item);
            $index[] = new IssueEntry($id, $number, $item->title, count($index), $item->release_date?->toDateString(), $publication->posterPath,
                $publication->saleDate, $publication->coverDate);
        }

        return new StoredIssues($comic, $index, array_values($items->all()));
    }
}
