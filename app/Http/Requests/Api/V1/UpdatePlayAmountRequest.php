<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsAmount;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Corrects the recorded cost of one play (games: minutes of that
 * playthrough). Null clears it; zero is not a cost, so it is refused rather
 * than quietly read as "clear".
 */
class UpdatePlayAmountRequest extends FormRequest
{
    use ReadsAmount;

    /** Ownership before the body: a foreign play is 404 whatever was sent. */
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->route('play'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['present', ...$this->amountRule()],
        ];
    }
}
