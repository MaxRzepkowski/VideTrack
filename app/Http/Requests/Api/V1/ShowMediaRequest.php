<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\Data\IssueEntry;
use Illuminate\Validation\Rule;

/** One position read in full, and whether its head of credits comes with it. */
class ShowMediaRequest extends MediaRequest
{
    /** The extra a reader may ask a title to carry. */
    public const INCLUDE_CREDITS = 'credits';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'include' => ['sometimes', Rule::in([self::INCLUDE_CREDITS])],
            // Printed issue number within this comic. Several editions can share it.
            'issue_number' => ['sometimes', 'required', 'string', 'max:'.IssueEntry::MAX_NUMBER_LENGTH, Rule::prohibitedIf(! $this->hasIssues())],
        ];
    }

    public function includesCredits(): bool
    {
        return $this->input('include') === self::INCLUDE_CREDITS;
    }
}
