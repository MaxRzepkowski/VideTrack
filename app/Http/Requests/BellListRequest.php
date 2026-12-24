<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ReadsForgivingQuery;
use App\Tracking\BellEntryKind;
use App\Tracking\Data\BellListFilters;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The bell list's address. Forgiving like every listing's: a value that no
 * longer makes sense falls back instead of failing the page.
 */
class BellListRequest extends FormRequest
{
    use ReadsForgivingQuery;

    public function filters(): BellListFilters
    {
        return new BellListFilters(
            kind: BellEntryKind::tryFrom($this->text('kind') ?? ''),
            type: $this->text('type'),
        );
    }

    public function page(): int
    {
        return max(1, $this->integer('page', 1));
    }
}
