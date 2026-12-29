<?php

namespace App\Http\Requests\Api\V1;

use App\Models\WatchCycle;

/**
 * Cancelling the newest rewatch, optionally naming the cycle the client saw
 * as the newest: a retried request, or a second tab, then cannot peel off
 * the one before.
 */
class CancelRewatchRequest extends WatchCyclesRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cycle' => ['sometimes', 'integer', 'min:'.WatchCycle::FIRST_REWATCH],
            // With cycle, send its cycleId to protect a new run with the same number.
            'cycle_id' => $this->cycleIdRule(),
        ];
    }
}
