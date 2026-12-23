<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsPage;

/** The history under one position, a page at a time. */
class MediaHistoryRequest extends MediaRequest
{
    use ReadsPage;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->pageRules();
    }
}
