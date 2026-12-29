<?php

namespace App\Events\Media;

use App\Models\MediaItem;
use Illuminate\Support\Collection;

/** Synchronous, before the series loses its old length or order. */
final readonly class IssueOrderChanging
{
    /** @var Collection<int, int> */
    private Collection $readers;

    /** Zero when the previous listing could not identify the issues in a reading. */
    public function __construct(public MediaItem $series, public int $indexedLength)
    {
        $this->readers = new Collection;
    }

    /** @param  list<int>  $ids */
    public function includeReaders(array $ids): void
    {
        foreach ($ids as $id) {
            $this->readers->put($id, $id);
        }
    }

    /** @return list<int> Readers to include when the finished order is announced. */
    public function readers(): array
    {
        return [...$this->readers];
    }
}
