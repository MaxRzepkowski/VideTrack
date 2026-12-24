<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Users\RecoverAccount;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class NewPasswordController extends Controller
{
    /**
     * Show the password reset page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws ValidationException
     */
    public function store(ResetPasswordRequest $request, RecoverAccount $recover): RedirectResponse
    {
        $credentials = $request->credentials();
        $disconnected = 0;

        // Broker validates the token, then runs the callback to persist the new password.
        $status = Password::reset(
            $credentials,
            function (User $user, string $password) use ($recover, &$disconnected): void {
                $disconnected = $recover->execute($user, $password);

                event(new PasswordReset($user));
            }
        );

        if (! is_string($status)) {
            throw new LogicException('The password broker answers with a translation key.');
        }

        if ($status === Password::PasswordReset) {
            return to_route('login')->with('status', $disconnected > 0 ? __('account.password_reset_providers_disconnected') : __($status));
        }

        throw ValidationException::withMessages([
            'email' => [__($status)],
        ]);
    }
}
