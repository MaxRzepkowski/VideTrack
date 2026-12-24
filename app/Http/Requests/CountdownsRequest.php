<?php

namespace App\Http\Requests;

use App\Enums\CountdownSort;
use App\Enums\SortDirection;
use App\Http\Requests\Concerns\ReadsForgivingQuery;
use App\Tracking\Data\CountdownFilters;
use App\Tracking\Surfaces\CountdownSet;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The countdowns page's address. Forgiving like every listing's: a value that
 * no longer makes sense falls back instead of failing the page.
 */
class CountdownsRequest extends FormRequest
{
    use ReadsForgivingQuery;

    public function countdownFilters(): CountdownFilters
    {
        return new CountdownFilters(
            sort: CountdownSort::tryFrom($this->text('sort') ?? '') ?? CountdownSort::Premiere,
            dir: SortDirection::tryFrom($this->text('dir') ?? '') ?? SortDirection::Asc,
            type: $this->text('type'),
            q: $this->searchTerm('q', CountdownSet::MAX_QUERY),
        );
    }

    public function page(): int
    {
        return max(1, $this->integer('page', 1));
    }
}
