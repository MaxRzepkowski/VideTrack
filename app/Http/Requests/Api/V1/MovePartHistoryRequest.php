<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\MediaRef;

class MovePartHistoryRequest extends MediaRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'target_id' => ['required', 'integer', 'min:1'],
            'target_ref' => ['required', 'string', 'max:'.MediaRef::MAX_LENGTH, MediaRef::FORMAT],
        ];
    }
}
