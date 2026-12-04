<?php

namespace App\Catalog\Creators;

use App\Catalog\CompanyRole;
use App\Catalog\Data\CompanyCredit;
use App\Catalog\Data\CreditedTitle;
use App\Catalog\Data\PersonCredit;
use App\Catalog\Department;

/**
 * Which of a creator's titles to list, and in what order. A filter picks
 * titles, not credits: a title the person directed and also wrote passes a
 * directing filter with both of their credits on it.
 */
final readonly class CreditFilters
{
    public function __construct(
        public ?string $type = null,
        /** A person's part; people only. */
        public ?Department $department = null,
        /** A company's or network's part; companies and networks only. */
        public ?CompanyRole $role = null,
        /** A person's titles only: they come whole from the catalogue. A company's come a chunk at a time, in the catalogue's order. */
        public CreditOrder $order = CreditOrder::Catalogue,
    ) {}

    /**
     * The catalogue's credits as titles, each once with all the creator did
     * on it, in the order the catalogue listed them first.
     *
     * @param  list<PersonCredit>|list<CompanyCredit>  $credits
     * @return list<CreditedTitle>
     */
    public function titlesOf(array $credits): array
    {
        $byTitle = [];

        foreach ($credits as $credit) {
            $byTitle[$credit->media->key()][] = $credit;
        }

        $titles = array_values(array_filter(
            array_map(fn (array $group): CreditedTitle => new CreditedTitle($group[0]->media, $group), array_values($byTitle)),
            $this->admits(...),
        ));

        if ($this->order === CreditOrder::Release) {
            // Oldest first; a title without a date yet goes last. The sort is stable, so ties keep the catalogue's order.
            usort($titles, fn (CreditedTitle $a, CreditedTitle $b): int => [$a->media->releaseDate === null, $a->media->releaseDate]
                <=> [$b->media->releaseDate === null, $b->media->releaseDate]);
        }

        return $titles;
    }

    private function admits(CreditedTitle $title): bool
    {
        if ($this->type !== null && $title->media->type !== $this->type) {
            return false;
        }

        return array_any($title->credits, fn (PersonCredit|CompanyCredit $credit): bool => $credit instanceof PersonCredit
            ? $this->department === null || $credit->department === $this->department
            : $this->role === null || $credit->role === $this->role);
    }
}
