<?php

namespace App\Http\Controllers\Settings;

use App\Accounts\FreshConfirmation;
use App\Accounts\Identity\Data\LinkedIdentity;
use App\Accounts\Identity\IdentityProviderRegistry;
use App\Actions\Users\UnlinkIdentity;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ConfirmAccountRequest;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The identity providers the user signs in with. Connecting is the trip to
 * the provider (IdentityController), which sets off from here once the user
 * confirms it is them; here they are also listed and disconnected. Without a
 * configured provider the page does not exist.
 */
class IdentitiesController extends Controller
{
    public function index(#[CurrentUser] User $viewer, IdentityProviderRegistry $providers): Response
    {
        abort_if($providers->codes() === [], 404);

        return Inertia::render('settings/Identities', [
            'identities' => $viewer->identities()->oldest()->get()->map(LinkedIdentity::of(...))->values()->all(),
        ]);
    }

    public function connect(ConfirmAccountRequest $request, string $provider, IdentityProviderRegistry $providers, FreshConfirmation $confirmation): SymfonyResponse
    {
        abort_if($providers->find($provider) === null, 404);

        $confirmation->record($provider);

        // A full visit: the trip leaves for the provider's own pages.
        return Inertia::location(route('identities.redirect', $provider));
    }

    public function destroy(Identity $identity, UnlinkIdentity $unlink): RedirectResponse
    {
        Gate::authorize('delete', $identity);

        $unlink->execute($identity);

        return back();
    }
}
