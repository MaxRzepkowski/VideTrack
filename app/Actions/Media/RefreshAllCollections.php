<?php

namespace App\Actions\Media;

use App\Catalog\Contracts\SupportsCollections;
use App\Catalog\Data\CollectionDetails;
use App\Catalog\ItemNotFoundException;
use App\Catalog\ProviderBusy;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderRegistry;
use App\Catalog\ProviderTurns;
use App\Library\Data\CollectionRefreshResult;
use App\Models\MediaList;
use App\Support\ExternalServiceException;
use App\Tasks\ProgressReporter;

/**
 * Asks the providers about every stored collection. One gone from its
 * provider is removed; one whose provider is disabled here is kept, for the
 * day it is enabled again; one its provider fails on, or has no time for, is
 * noted and left for the next pass, and the rest go on.
 */
final readonly class RefreshAllCollections
{
    /** Slept through in one pass: a third of its half hour, with the queue waiting behind it. */
    private const PATIENCE_SECONDS = 600;

    public function __construct(
        private ProviderRegistry $providers,
        private ProviderHealth $health,
        private RefreshCollection $refresh,
        private RemoveVanishedCollection $remove,
    ) {}

    public function execute(string $locale, ProgressReporter $progress): CollectionRefreshResult
    {
        $turns = new ProviderTurns($this->health, self::PATIENCE_SECONDS);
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
                $skipped[] = __('tasks.note_provider_disabled', ['title' => $list->title]);

                continue;
            }

            if (! $provider instanceof SupportsCollections || $turns->skips($source['provider'])) {
                continue;
            }

            try {
                $collection = $turns->ask($source['provider'], fn (): CollectionDetails => $provider->collection($source['ref'], $locale));
                $notified += $this->refresh->execute($source['provider'], $collection, $locale, $turns);
                $refreshed++;
            } catch (ProviderBusy) {
                // Said by the turns, once for the provider.
            } catch (ItemNotFoundException) {
                $this->remove->execute($list);
                $removed[] = __('tasks.note_removed_gone', ['title' => $list->title]);
            } catch (ExternalServiceException $e) {
                $errors[] = "{$list->title}: {$e->wording()}";
            }

            $progress->report(fn (): string => __('tasks.progress_syncing_collection', ['current' => $index + 1, 'total' => $total]));
        }

        return new CollectionRefreshResult($total, $refreshed, $notified, $removed, $skipped, [...$errors, ...$turns->lines($this->providers)]);
    }
}
