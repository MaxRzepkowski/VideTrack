<?php

namespace App\Http\Controllers\Auth;

use App\Accounts\AccountEmail;
use App\Http\Controllers\Controller;
use App\Support\Delivery\OutgoingMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller
{
    /**
     * Show the password reset link request page. Without a mailer that sends,
     * the page directs users to their administrator for help.
     */
    public function create(Request $request): Response
    {
        $sendsMail = OutgoingMail::enabled();

        return Inertia::render('auth/ForgotPassword', [
            'status' => $sendsMail ? $request->session()->get('status') : null,
            'sendsMail' => $sendsMail,
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        if (! OutgoingMail::enabled()) {
            return to_route('password.request');
        }

        $request->validate([
            'email' => 'required|email',
        ]);

        Password::sendResetLink(['email' => AccountEmail::normalize($request->string('email')->value())]);

        return back()->with('status', __('account.a_reset_link_will_be_sent'));
    }
}
