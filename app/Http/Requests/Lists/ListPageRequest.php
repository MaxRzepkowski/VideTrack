<?php

namespace App\Http\Requests\Lists;

use App\Http\Requests\Concerns\ReadsListBrowse;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The address of a list's page and of its download. Forgiving: back, refresh
 * and shared links keep their place, and a value that no longer makes sense
 * falls back to the default instead of failing the page.
 */
class ListPageRequest extends FormRequest
{
    use ReadsListBrowse;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string'],
            'genre' => ['nullable', 'string'],
            'page' => ['nullable'],
        ];
    }

    public function page(): int
    {
        return max(1, $this->integer('page', 1));
    }
}
