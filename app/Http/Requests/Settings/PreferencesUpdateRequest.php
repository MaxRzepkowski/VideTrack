<?php

namespace App\Http\Requests\Settings;

use App\Accounts\Preferences\PreferenceRules;
use App\Support\Payload;
use Illuminate\Foundation\Http\FormRequest;

class PreferencesUpdateRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return app(PreferenceRules::class)->rules();
    }

    /**
     * The settings the page sent, as the preferences store them.
     *
     * @return array<string, mixed>
     */
    public function preferences(): array
    {
        return PreferenceRules::stored(Payload::named($this->validated()));
    }
}
