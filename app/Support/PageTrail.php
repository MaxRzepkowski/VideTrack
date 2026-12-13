<?php

namespace App\Support;

/**
 * The way through a service's pages, one answer at a time, so a service that
 * keeps pointing on cannot keep a run reading forever. A way on it gave
 * before (a cursor, a next-page address) would go round in circles; an empty
 * page that still points on brings nothing to read and, for a reader that
 * counts its own pages, would never end. Both are refused as the service's
 * fault, so the run says so instead of stopping short or never stopping.
 */
final class PageTrail
{
    /** @var array<string, true> */
    private array $seen = [];

    /**
     * @param  class-string<ServiceRejected>  $refusal  what the service's own refusals are thrown as
     */
    public function __construct(
        private readonly string $service,
        private readonly string $refusal,
    ) {}

    /**
     * Whether to ask for the page $next points to, after a page that held $items.
     *
     * @throws ServiceRejected the service pointed on without sending anything new
     */
    public function goesOn(?string $next, int $items): bool
    {
        if ($next === null) {
            return false;
        }

        if ($items === 0 || isset($this->seen[$next])) {
            throw new ($this->refusal)('import.service_sent_nothing_new', ['service' => $this->service]);
        }

        $this->seen[$next] = true;

        return true;
    }
}
