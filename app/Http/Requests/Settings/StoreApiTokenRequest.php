<?php

namespace App\Http\Requests\Settings;

use App\Accounts\TokenAbility;
use App\Http\Requests\Concerns\ReadsViewerCalendar;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class StoreApiTokenRequest extends FormRequest
{
    use ReadsViewerCalendar;

    public const NAME_MAX = 60;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::NAME_MAX],
            // Read is implied — a token that cannot read is of no use.
            'write' => ['sometimes', 'boolean'],
            // After the viewer's today: past their midnight it is already tomorrow there.
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after:'.$this->viewerCalendar()->today()->toDateString()],
        ];
    }

    public function name(): string
    {
        return $this->string('name')->toString();
    }

    /** @return list<string> */
    public function abilities(): array
    {
        $abilities = $this->boolean('write') ? [TokenAbility::Read, TokenAbility::Write] : [TokenAbility::Read];

        return array_map(fn (TokenAbility $ability): string => $ability->value, $abilities);
    }

    /**
     * The picked day is a day on the user's own calendar: the token lasts
     * until it ends there, not where the server keeps its clock.
     */
    public function expiresAt(): ?CarbonImmutable
    {
        $day = $this->string('expires_at')->toString();

        return $day === '' ? null : StoredTime::of($this->viewerCalendar()->endOf($day));
    }
}
