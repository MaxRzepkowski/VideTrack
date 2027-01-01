<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ReadsAmount;
use App\Http\Requests\Concerns\ReadsMoments;
use App\Library\Data\PlayCorrection;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Corrects one play: when it was, what it cost (games: minutes of that
 * playthrough), or both. A null amount clears it; zero is not a cost, so it
 * is refused rather than quietly read as "clear".
 */
class UpdatePlayRequest extends FormRequest
{
    use ReadsAmount;
    use ReadsMoments;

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
            'watched_at' => ['sometimes', 'string', $this->timestampRule()],
            'amount' => [Rule::when(! $this->has('watched_at'), 'present'), ...$this->amountRule()],
        ];
    }

    public function correction(): PlayCorrection
    {
        if (! $this->has('watched_at')) {
            return PlayCorrection::amount($this->amount());
        }

        $watchedAt = $this->viewingMoment((string) $this->string('watched_at'));

        return $this->has('amount')
            ? PlayCorrection::amount($this->amount())->andDate($watchedAt)
            : PlayCorrection::date($watchedAt);
    }
}
