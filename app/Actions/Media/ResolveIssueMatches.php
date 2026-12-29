<?php

namespace App\Actions\Media;

use App\Catalog\Data\IssueEntry;

/** One printed number can name several issues. Never pick an edition for the reader. */
final readonly class ResolveIssueMatches
{
    /**
     * @param  list<IssueEntry>  $index
     * @return list<array{type: string, ref: string, issueNumber: string, title: string}>
     */
    public function execute(string $seriesRef, array $index, string $number, string $issueType): array
    {
        $matches = [];

        foreach ($index as $entry) {
            if (IssueEntry::matchesNumber($entry->number, $number)) {
                $matches[] = [
                    'type' => $issueType, 'ref' => $seriesRef.':'.$entry->id,
                    'issueNumber' => $entry->number, 'title' => $entry->title,
                ];
            }
        }

        return $matches;
    }
}
