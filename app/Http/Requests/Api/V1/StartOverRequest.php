<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Http\Requests\Concerns\ReadsAmount;
use App\Library\AttemptStatus;
use App\Library\DateWord;
use App\Library\WatchedAt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Starting a title over takes a type that holds attempts
 * ({@see MediaTypeDefinition::startsOver()}). A title of its own takes the new
 * attempt's status; a closed one takes when it was finished or given up on,
 * now unless told otherwise, and its count. A show starts a cycle, whose
 * status its episodes decide.
 */
class StartOverRequest extends MediaRequest
{
    use ReadsAmount;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', Rule::enum(AttemptStatus::class)],
            'watched_at' => ['sometimes', 'string', $this->timestampRule()],
            // In the type's progress unit (games: minutes); ignored for types without one.
            'amount' => $this->amountRule(),
        ];
    }

    public function status(): ?AttemptStatus
    {
        return $this->enum('status', AttemptStatus::class);
    }

    public function watchedAt(): WatchedAt
    {
        return $this->viewingMoment($this->filled('watched_at') ? (string) $this->string('watched_at') : DateWord::Now->value);
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $definition = app(MediaTypeRegistry::class)->get($this->mediaType());

                if (! $definition->startsOver()) {
                    $validator->errors()->add('type', __('media.this_title_type_cannot_be_started_over'));

                    return;
                }

                $status = $this->status();

                if ($status !== null && ! $definition->playable) {
                    $validator->errors()->add('status', __('media.a_new_cycle_takes_no_status'));
                }

                if ($status === AttemptStatus::InProgress && ! $definition->takesProgressStatus()) {
                    $validator->errors()->add('status', __('media.this_title_type_has_no_progress_of_its_own'));
                }
            },
        ];
    }
}
