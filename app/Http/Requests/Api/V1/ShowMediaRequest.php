<?php

namespace App\Http\Requests\Api\V1;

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
            ...parent::rules(),
            'include' => ['sometimes', Rule::in([self::INCLUDE_CREDITS])],
        ];
    }

    public function includesCredits(): bool
    {
        return $this->input('include') === self::INCLUDE_CREDITS;
    }
}
