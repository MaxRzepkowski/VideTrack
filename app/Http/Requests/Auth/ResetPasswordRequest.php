<?php

namespace App\Http\Requests\Auth;

use App\Accounts\AccountEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ResetPasswordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }

    /**
     * What the password broker checks the reset against.
     *
     * @return array{token: string, email: string, password: string}
     */
    public function credentials(): array
    {
        return [
            'token' => $this->string('token')->toString(),
            'email' => AccountEmail::normalize($this->string('email')->value()),
            'password' => $this->string('password')->toString(),
        ];
    }
}
