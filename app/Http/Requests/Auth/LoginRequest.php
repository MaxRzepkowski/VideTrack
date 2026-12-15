<?php

namespace App\Http\Requests\Auth;

use App\Accounts\Username;
use App\Http\ClientAddress;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * A sign-in with a password, the account named by its e-mail or its username:
 * a username holds no "@", so what was typed says which it is.
 */
class LoginRequest extends FormRequest
{
    /** Wrong passwords from one address, whichever account they name, before it waits. */
    public const ATTEMPTS_PER_ADDRESS = 5;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::attempt([...Username::lookup($this->string('login')->value()), 'password' => $this->string('password')->value()], $this->boolean('remember'))) {
            $this->countFailure();

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }

        if (Auth::user()?->isBlocked() === true) {
            Auth::guard('web')->logout();
            $this->countFailure();

            throw ValidationException::withMessages([
                'login' => trans('auth.blocked'),
            ]);
        }

        // A sign-in that works leaves the count to run out: clearing it
        // would let a guesser's own account reset the guesses at another's.
    }

    private function countFailure(): void
    {
        RateLimiter::hit($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::ATTEMPTS_PER_ADDRESS)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request: the address alone,
     * an IPv6 one as its whole /64 network.
     * A guess at any account counts, so naming many accounts from one address
     * buys no more tries, and guesses from elsewhere never lock an account's
     * owner out.
     */
    public function throttleKey(): string
    {
        return 'login|'.ClientAddress::bucket($this);
    }
}
