<?php

namespace App\Actions\Media;

use App\Models\MediaList;

/**
 * Resolves a provider collection to its local system list, creating it on
 * the first visit (positions persist on first interaction). An
 * existing list is served as-is — the scheduled task keeps it fresh.
 */
final readonly class MaterializeCollection
{
    public function __construct(
        private ResolveCollection $collections,
        private SyncCollectionList $sync,
    ) {}

    public function execute(string $providerCode, string $ref, string $locale): MediaList
    {
        $existing = MediaList::query()
            ->whereNull('user_id')
            ->where('system_key', MediaList::collectionKey($providerCode, $ref))
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->sync->execute($providerCode, $this->collections->execute($providerCode, $ref, $locale), $locale)->list;
    }
}
