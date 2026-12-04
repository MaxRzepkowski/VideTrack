<?php

namespace App\Catalog\Data;

/**
 * One title in a creator's catalogue with everything the creator did on it:
 * a person who directed and wrote it, a studio that developed and published
 * it. The catalogue lists each part as its own entry; a reader wants the
 * title once.
 */
final readonly class CreditedTitle
{
    /**
     * A person's credits or a company's, never both.
     *
     * @param  non-empty-list<PersonCredit|CompanyCredit>  $credits
     */
    public function __construct(
        public MediaSummary $media,
        public array $credits,
    ) {}
}
