<?php

namespace App\Http\Requests\Api\V1;

use App\Catalog\MediaTypeRegistry;
use App\Http\Requests\Concerns\ReadsAmount;
use Illuminate\Validation\Validator;

class UpdateProgressRequest extends MediaRequest
{
    use ReadsAmount;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Add a session in the title's unit. Supply exactly one non-null value, `add` or `set`.
            'add' => ['required_without:set', 'prohibits:set', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT],
            // Replace the total in the title's unit, including zero. Supply exactly one non-null value, `add` or `set`.
            'set' => ['required_without:add', 'prohibits:add', 'nullable', 'integer', 'min:0', 'max:'.self::MAX_AMOUNT],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $definition = app(MediaTypeRegistry::class)->get($this->mediaType());

                // Only flat progress types record sessions; shows derive
                // their progress from episode plays.
                if ($definition->progressUnit === null) {
                    $validator->errors()->add('type', __('app.this_title_type_has_no_recordable'));
                }
            },
        ];
    }

    public function addAmount(): ?int
    {
        return $this->filled('add') ? (int) $this->integer('add') : null;
    }

    public function setAmount(): ?int
    {
        return $this->filled('set') ? (int) $this->integer('set') : null;
    }
}
