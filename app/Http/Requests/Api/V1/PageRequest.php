<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsPage;
use Illuminate\Foundation\Http\FormRequest;

/** A plain paged listing: which page and how many on it, nothing else. */
class PageRequest extends FormRequest
{
    use ReadsPage;

    /** A page of a v1 list when the client asks for no size. */
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /** Far past any listing, and well inside what a database can count to as an offset. */
    public const MAX_PAGE = 1_000_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->pageRules();
    }
}
