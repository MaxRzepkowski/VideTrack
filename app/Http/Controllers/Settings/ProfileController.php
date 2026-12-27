<?php

namespace App\Http\Controllers\Settings;

use App\Accounts\ProfileField;
use App\Actions\Users\DeleteAccount;
use App\Actions\Users\UpdateProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\DeleteAccountRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(): Response
    {
        return Inertia::render('settings/Profile', ['languages' => Locales::choices(), 'bioMax' => ProfileField::BIO_MAX]);
    }

    /**
     * Update the user's profile information. The avatar travels with the
     * same form (staged client-side, persisted only on save).
     */
    public function update(#[CurrentUser] User $viewer, ProfileUpdateRequest $request, UpdateProfile $update): RedirectResponse
    {
        $update->execute($viewer, $request->profile(), $request->avatar());

        return to_route('settings.profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(#[CurrentUser] User $viewer, DeleteAccountRequest $request, DeleteAccount $deleteAccount): RedirectResponse
    {
        Auth::logout();

        $deleteAccount->execute($viewer);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
