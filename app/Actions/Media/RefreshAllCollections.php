<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsCollections;
use App\Catalog\ItemNotFoundException;
use App\Catalog\KeyRefusals;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderRegistry;
use App\Library\Data\CollectionRefreshResult;
use App\Models\MediaList;
use App\Support\ExternalServiceException;
use App\Tasks\ProgressReporter;

/**
 * Asks the providers about every stored collection. One gone from its
 * provider is removed; one whose provider is disabled here is kept, for the
 * day it is enabled again; one its provider fails on is noted and left for
 * the next pass, and the rest go on.
 */
final readonly class RefreshAllCollections
{
    public function __construct(
        private ProviderRegistry $providers,
        private ProviderHealth $health,
        private RefreshCollection $refresh,
        private RemoveVanishedCollection $remove,
    ) {}

    public function execute(string $locale, ProgressReporter $progress): CollectionRefreshResult
    {
        $refusals = new KeyRefusals($this->health);
        $lists = MediaList::query()->collections()->get();
        $total = $lists->count();
        $refreshed = 0;
        $notified = 0;
        $removed = [];
        $skipped = [];
        $errors = [];

        foreach ($lists->values() as $index => $list) {
            $source = $list->collectionSource();

            if ($source === null) {
                continue;
            }

            $provider = $this->providers->find($source['provider']);

            if ($provider === null) {
                $skipped[] = "{$list->title}: skipped (its provider is disabled on this instance).";

                continue;
            }

            if (! $provider instanceof SupportsCollections || $refusals->skips($source['provider'])) {
                continue;
            }

            try {
                $notified += $this->refresh->execute($source['provider'], $provider->collection($source['ref'], $locale), $locale);
                $refreshed++;
            } catch (ItemNotFoundException) {
                $this->remove->execute($list);
                $removed[] = "{$list->title}: removed (no longer at the provider).";
            } catch (ExternalServiceException $e) {
                $errors[] = "{$list->title}: {$e->wording()}";
            }

            $progress->report(fn (): string => __('tasks.progress_syncing_collection', ['current' => $index + 1, 'total' => $total]));
        }

        return new CollectionRefreshResult($total, $refreshed, $notified, $removed, $skipped, [...$errors, ...$refusals->lines()]);
    }
}
