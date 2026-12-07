<?php

namespace App\Integrations\Import;

use App\Catalog\ProviderBusy;
use RuntimeException;

/**
 * A catalog provider asked the run to wait longer than is worth sleeping
 * through, yet not so long that its entries should be given up: the whole run
 * comes back once the wait is over and reads again what it had read, every
 * write being idempotent. Not a kind of unavailability, so no catch of a
 * service's failure takes it for one entry's.
 */
final class ImportPostponed extends RuntimeException
{
    /** The longest wait a run is postponed for; a longer one (a daily budget) costs the entry instead. */
    public const LONGEST_WAIT_SECONDS = 900;

    public readonly int $retryAfterSeconds;

    public function __construct(ProviderBusy $busy)
    {
        parent::__construct('A catalog provider asked the import to wait.', previous: $busy);
        $this->retryAfterSeconds = $busy->retryAfterSeconds;
    }

    /** Why the run ends, when it has been postponed as often as a run may be. */
    public function wording(?string $locale = null): string
    {
        return __('import.catalog_busy_try_later', [], $locale);
    }
}
