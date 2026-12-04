<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsListBrowse;

/** A page of a list's positions, searched, filtered and sorted as the list's page does. */
class ShowListRequest extends PageRequest
{
    use ReadsListBrowse;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            ...$this->listBrowseRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function page(): int
    {
        return $this->integer('page', 1);
    }
}
