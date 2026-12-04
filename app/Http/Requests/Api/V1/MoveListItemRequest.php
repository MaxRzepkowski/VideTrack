<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/** Where one position of a list goes: a place in its manual order, 1 being the first. */
class MoveListItemRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'position' => ['required', 'integer', 'min:1'],
        ];
    }

    public function position(): int
    {
        return $this->integer('position');
    }
}
