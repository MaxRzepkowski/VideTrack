<?php

namespace App\Http\Requests\Concerns;

use App\Http\Requests\Api\V1\PageRequest;

/** Which page of a v1 listing the client asks for. */
trait ReadsPageNumber
{
    public function page(): int
    {
        return $this->integer('page', 1);
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageNumberRules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:'.PageRequest::MAX_PAGE],
        ];
    }
}
