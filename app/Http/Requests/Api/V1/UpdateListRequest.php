<?php

namespace App\Http\Requests\Api\V1;

use App\Models\MediaList;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * A list's details, each field optional: what is left out keeps its value,
 * so a client changing one field does not have to read the list first.
 */
class UpdateListRequest extends FormRequest
{
    public const MAX_DESCRIPTION_LENGTH = 1000;

    /** Before the rules: they depend on what list it is, which a stranger must not learn. */
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->list());
    }

    /**
     * The list is asked for in a closure: the spec is written from these rules without one.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The watchlist has no title to send: it is named in the
            // reader's language, and only its visibility changes.
            'title' => ['sometimes', 'nullable', Rule::requiredIf(fn (): bool => ! $this->list()->isSystem()), 'string', 'max:'.StoreListRequest::MAX_TITLE_LENGTH],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_DESCRIPTION_LENGTH],
            'is_public' => ['sometimes', 'boolean'],
        ];
    }

    private function list(): MediaList
    {
        $list = $this->route('list');

        return $list instanceof MediaList ? $list : throw new LogicException('A list update is routed to its list.');
    }

    public function title(): ?string
    {
        return $this->has('title') ? $this->string('title')->toString() : $this->list()->title;
    }

    /** An empty description sent clears it. */
    public function description(): ?string
    {
        if (! $this->has('description')) {
            return $this->list()->description;
        }

        return $this->filled('description') ? $this->string('description')->toString() : null;
    }

    public function isPublic(): bool
    {
        return $this->has('is_public') ? $this->boolean('is_public') : $this->list()->is_public;
    }
}
