<?php

namespace App\Http\Controllers\Auth;

use App\Accounts\PasswordLogin;
use App\Actions\Users\ForgetSignedOutBrowser;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request, PasswordLogin $passwordLogin): Response
    {
        return Inertia::render('auth/Login', [
            'canResetPassword' => $passwordLogin->isEnabled() && Route::has('password.request'),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request, #[CurrentUser] User $viewer, ForgetSignedOutBrowser $forget): RedirectResponse
    {
        // The browser names its push subscription: the row goes even when the push service never heard it drop.
        $request->validate(['endpoint' => ['nullable', 'string', 'max:'.PushSubscription::ENDPOINT_MAX]]);

        if ($request->filled('endpoint')) {
            $forget->execute($viewer, $request->string('endpoint')->value());
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Pages kept encrypted in the browser's history (a new API token)
        // lose their key with the session.
        Inertia::clearHistory();

        return redirect('/');
    }
}
