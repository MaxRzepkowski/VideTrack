<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\CatalogSearch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchRequest extends FormRequest
{
    public const MAX_QUERY_LENGTH = 200;

    /** Results a client may ask for at most; a catalog's first page is about this long. */
    public const MAX_LIMIT = 50;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'max:'.self::MAX_QUERY_LENGTH],
            'scope' => ['sometimes', 'string', 'max:50'],
            // What is wanted rather than which catalog: the scope serving it is found here.
            'type' => ['sometimes', 'string', Rule::in(app(CatalogSearch::class)->scopes()->allTypes()), 'prohibits:scope'],
            // A search is not paged: the first results, as many as asked for.
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ];
    }

    public function term(): string
    {
        return trim($this->string('q')->toString());
    }

    public function scope(): string
    {
        return trim($this->string('scope')->toString());
    }

    public function type(): ?string
    {
        return $this->filled('type') ? $this->string('type')->toString() : null;
    }

    /** Null when the client wants every result. */
    public function limit(): ?int
    {
        return $this->filled('limit') ? $this->integer('limit') : null;
    }
}
