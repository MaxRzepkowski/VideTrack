<?php

namespace App\Http\Requests\Concerns;

/**
 * What an attempt took, in its type's progress unit (games: minutes, books:
 * pages), as every write that records one reads it. Zero is not a cost, so it
 * is refused rather than quietly read as "none".
 */
trait ReadsAmount
{
    /** Far past any real playthrough or book, low enough to keep sums in range. */
    public const int MAX_AMOUNT = 1_000_000;

    public function amount(): ?int
    {
        return $this->filled('amount') ? (int) $this->integer('amount') : null;
    }

    /**
     * @return list<string>
     */
    protected function amountRule(): array
    {
        return ['nullable', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT];
    }
}
