<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsPageSize;

/** The history under one position, a page at a time. */
class MediaHistoryRequest extends MediaRequest
{
    use ReadsPageSize;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            ...$this->pageSizeRules(),
        ];
    }
}
