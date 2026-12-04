<?php

namespace App\Http\Requests\Concerns;

use App\Catalog\Creators\CreatorKind;
use App\Catalog\MediaTypeRegistry;
use App\Enums\SortDirection;
use App\Library\Data\ListBrowse;
use App\Library\ListSort;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * How a list is browsed, from the address: the same parameters on the list's
 * page, its download and the API. The page is forgiving (a stale or hand-edited
 * address falls back to the default); the API validates the same parameters
 * with {@see listBrowseRules()} first.
 */
trait ReadsListBrowse
{
    /** A huge search term must not bloat the query. */
    private const MAX_LIST_QUERY = 100;

    public function listBrowse(): ListBrowse
    {
        $sort = ListSort::tryFrom((string) $this->string('sort')) ?? ListSort::Order;
        $type = (string) $this->string('type');
        $q = trim((string) $this->string('q'));
        $genre = trim((string) $this->string('genre'));

        return new ListBrowse(
            sort: $sort,
            dir: SortDirection::tryFrom((string) $this->string('dir')) ?? $sort->naturalDirection(),
            q: $q === '' ? null : mb_substr($q, 0, self::MAX_LIST_QUERY),
            type: in_array($type, $this->listTypes(), true) ? $type : null,
            genre: $genre === '' ? null : $genre,
            from: $this->listDay('from'),
            to: $this->listDay('to'),
            hideRated: $this->boolean('hide_rated'),
            hideCompleted: $this->boolean('hide_completed'),
            editing: $this->boolean('edit'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function listBrowseRules(): array
    {
        return [
            'sort' => ['sometimes', Rule::enum(ListSort::class)],
            'dir' => ['sometimes', Rule::enum(SortDirection::class)],
            'q' => ['sometimes', 'string', 'max:'.self::MAX_LIST_QUERY],
            'type' => ['sometimes', Rule::in($this->listTypes())],
            'genre' => ['sometimes', 'string'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'hide_rated' => ['sometimes', 'boolean'],
            'hide_completed' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<string> what a position's card can be: a media type, a person, a company */
    private function listTypes(): array
    {
        return [...array_keys(app(MediaTypeRegistry::class)->all()), CreatorKind::PERSON_CARD, CreatorKind::COMPANY_CARD];
    }

    private function listDay(string $key): ?string
    {
        $value = (string) $this->string($key);

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->toDateString();
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
