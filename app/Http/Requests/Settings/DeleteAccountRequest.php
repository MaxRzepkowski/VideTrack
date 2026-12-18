<?php

namespace App\Http\Requests\Settings;

use App\Accounts\Administrators;
use App\Http\Requests\Settings\Concerns\ConfirmsAccount;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Someone deleting their account: confirmed like any change that cannot be
 * undone, and refused for the instance's only administrator, under the field
 * they confirmed with, once the confirmation holds.
 */
class DeleteAccountRequest extends FormRequest
{
    use ConfirmsAccount;

    private const CONFIRM_PASSWORD = 'password';

    private const CONFIRM_USERNAME = 'username';

    /**
     * @return array<string, mixed>
     */
    public function rules(#[CurrentUser] User $viewer): array
    {
        return $this->confirmationRules($viewer, self::CONFIRM_PASSWORD, self::CONFIRM_USERNAME);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->confirmationMessages(self::CONFIRM_USERNAME);
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(Administrators $administrators, #[CurrentUser] User $viewer): array
    {
        return [function (Validator $validator) use ($administrators, $viewer): void {
            if ($validator->errors()->isEmpty() && $administrators->isOnlyActive($viewer)) {
                $validator->errors()->add(
                    $this->confirmationField($viewer, self::CONFIRM_PASSWORD, self::CONFIRM_USERNAME),
                    __('settings.only_administrator_cannot_delete'),
                );
            }
        }];
    }
}
