<?php

namespace App\Actions\Media;

use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorPages;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\Creators\CreditFilters;
use App\Catalog\Creators\UnknownCreator;
use App\Catalog\Data\CompanyDetails;
use App\Catalog\Data\CreatorCredits;
use App\Catalog\MatureChoices;
use App\Support\ExternalServiceException;

/**
 * A creator's titles as a list to read through: each title once with all
 * the creator did on it, cut to the filters. A person's are the creator
 * page's whole filmography, paged here; a company's or network's come a
 * chunk at a time, the first with the page (the library's copy when the
 * catalogue fails), the later ones from the catalogue alone, as the page's
 * do. Nothing is stored.
 */
final readonly class BuildCreatorCredits
{
    /**
     * A person's titles a page holds: about as many as a studio's chunk, so
     * a filmography of hundreds of titles does not reach a reader at once.
     */
    public const PERSON_PAGE_SIZE = 100;

    public function __construct(
        private ResolveCreatorPage $resolve,
        private CreatorPages $pages,
    ) {}

    /**
     * Null when nothing on this instance serves the creator.
     *
     * @throws UnknownCreator|ExternalServiceException
     */
    public function execute(CreatorRef $creator, int $page, CreditFilters $filters, string $locale, MatureChoices $mature): ?CreatorCredits
    {
        $person = $creator->kind === CreatorKind::Person;

        if ($person || $page === 1) {
            $resolved = $this->resolve->execute($creator, $locale, $mature);

            if ($resolved === null) {
                return null;
            }

            $details = $resolved->details;
            $titles = $filters->titlesOf($details->credits);

            // A filmography comes whole and is paged here, after the filters and the order.
            return $person
                ? new CreatorCredits(
                    $details->name,
                    array_slice($titles, ($page - 1) * self::PERSON_PAGE_SIZE, self::PERSON_PAGE_SIZE),
                    hasMore: count($titles) > $page * self::PERSON_PAGE_SIZE,
                    fromLibrary: $resolved->fromLibrary,
                )
                : new CreatorCredits(
                    $details->name,
                    $titles,
                    hasMore: $details instanceof CompanyDetails && $details->hasMoreCredits,
                    fromLibrary: $resolved->fromLibrary,
                );
        }

        if (! $this->pages->serves($creator)) {
            return null;
        }

        $chunk = $this->pages->credits($creator, $locale, $mature, $page);

        return new CreatorCredits(null, $filters->titlesOf($chunk->credits), hasMore: $chunk->hasMore);
    }
}
