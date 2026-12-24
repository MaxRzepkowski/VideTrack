<?php

namespace App\Http\Requests\Suggestions;

use App\Catalog\MediaTypeRegistry;
use App\Enums\SortDirection;
use App\Http\Requests\Concerns\ReadsForgivingQuery;
use App\Suggestions\Data\ShelfQuery;
use App\Suggestions\ShelfSort;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A suggestion shelf's address. Forgiving like every listing's: a value that
 * no longer makes sense falls back instead of failing the page.
 */
class ShelfRequest extends FormRequest
{
    use ReadsForgivingQuery;

    /** A huge search term must not bloat the filtering. */
    private const MAX_QUERY = 100;

    public function shelfQuery(): ShelfQuery
    {
        $type = $this->text('type');
        $decade = $this->integer('decade');

        return new ShelfQuery(
            sort: ShelfSort::tryFrom($this->text('sort') ?? '') ?? ShelfSort::Suggested,
            dir: SortDirection::tryFrom($this->text('dir') ?? '') ?? SortDirection::Asc,
            type: $type !== null && app(MediaTypeRegistry::class)->has($type) ? $type : null,
            origin: $this->text('origin'),
            decade: $decade > 0 && $decade % 10 === 0 ? $decade : null,
            q: $this->searchTerm('q', self::MAX_QUERY),
            page: max(1, $this->integer('page', 1)),
        );
    }
}
