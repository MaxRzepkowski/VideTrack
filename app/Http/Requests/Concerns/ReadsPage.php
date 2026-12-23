<?php

namespace App\Http\Requests\Concerns;

use App\Http\Requests\Api\V1\PageRequest;

/**
 * The page and the page size of a paged v1 listing: PageRequest's, and the
 * same rules for a request that extends another one (a listing under one
 * position) and so cannot extend PageRequest.
 */
trait ReadsPage
{
    use ReadsPageNumber;

    public function perPage(): int
    {
        return $this->integer('per_page', PageRequest::DEFAULT_PER_PAGE);
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageRules(): array
    {
        return [
            ...$this->pageNumberRules(),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.PageRequest::MAX_PER_PAGE],
        ];
    }
}
