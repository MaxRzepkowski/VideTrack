<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsPageSize;
use Illuminate\Foundation\Http\FormRequest;

/** A plain paged listing: how many per page, nothing else. */
class PageRequest extends FormRequest
{
    use ReadsPageSize;

    /** A page of a v1 list when the client asks for no size. */
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->pageSizeRules();
    }
}
