<?php

namespace App\Http\Requests\Users;

use App\Enums\MediaUserStatus;
use App\Enums\ProgressSort;
use App\Enums\SortDirection;
use App\Http\Requests\Concerns\ReadsForgivingQuery;
use App\Users\Data\ProgressFilters;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The address of the "in progress" panel. Forgiving like every panel's: a
 * value that no longer makes sense falls back instead of failing the page.
 */
class ProgressPanelRequest extends FormRequest
{
    use ReadsForgivingQuery;

    /** A huge search term must not bloat the filtering. */
    private const MAX_QUERY = 100;

    public function progressFilters(): ProgressFilters
    {
        $status = MediaUserStatus::tryFrom($this->text('status') ?? '');

        return new ProgressFilters(
            sort: ProgressSort::tryFrom($this->text('sort') ?? '') ?? ProgressSort::Activity,
            dir: SortDirection::tryFrom($this->text('dir') ?? '') ?? SortDirection::Asc,
            type: $this->text('type'),
            // The two shelves are the only statuses this panel shows.
            status: in_array($status, [MediaUserStatus::InProgress, MediaUserStatus::OnHold], true) ? $status : null,
            q: $this->searchTerm('q', self::MAX_QUERY),
        );
    }
}
