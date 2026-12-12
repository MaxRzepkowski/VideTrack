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
            ...parent::rules(),
            'cycle' => ['sometimes', 'integer', 'min:'.WatchCycle::FIRST_REWATCH],
        ];
    }

    /** The cycle the cancel is meant for; null when the client did not say. */
    public function expectedCycle(): ?int
    {
        return $this->filled('cycle') ? $this->integer('cycle') : null;
    }
}
