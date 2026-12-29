<?php

namespace App\Http\Requests\Api\V1;

class DestroyPlaysRequest extends MediaRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Refuse to clear the history if the active cycle has changed.
            'cycle' => ['sometimes', 'integer', 'min:1'],
            // With an explicit cycle, send its cycleId to protect a new run with the same number.
            'cycle_id' => $this->cycleIdRule(),
        ];
    }
}
