<?php

namespace App\Http\Requests\Media;

use App\Catalog\Data\DiscoverQuery;
use App\Catalog\Discovery;
use App\Http\Requests\Concerns\ReadsForgivingQuery;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The discover page's address. Every part is forgiving: these are links that
 * age (a page past the end, a dropped genre), and an aged link opens the
 * nearest sensible page rather than an error.
 */
class DiscoverRequest extends FormRequest
{
    use ReadsForgivingQuery;

    public function discoverQuery(): DiscoverQuery
    {
        $filters = $this->input('f');

        return new DiscoverQuery(
            type: $this->text('type') ?? app(Discovery::class)->defaultType() ?? '',
            genre: $this->text('genre'),
            filters: is_array($filters) ? $filters : null,
            page: max(1, $this->integer('page', 1)),
        );
    }
}
