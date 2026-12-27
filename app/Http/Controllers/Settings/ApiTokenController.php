<?php

namespace App\Http\Controllers\Settings;

use App\Accounts\Data\ApiTokenItem;
use App\Actions\Users\IssueApiToken;
use App\Actions\Users\RevokeApiToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreApiTokenRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Personal access tokens for the REST API. A token is the user's own key to
 * their own instance — there is no OAuth dance here, and nobody else's
 * account is ever involved.
 */
class ApiTokenController extends Controller
{
    public function index(#[CurrentUser] User $viewer): Response
    {
        return Inertia::render('settings/Api', [
            'tokens' => $viewer->tokens()
                ->get()
                ->map(ApiTokenItem::of(...))
                ->values()
                ->all(),
            // Shown once, right after creation: the database keeps only its hash.
            'createdToken' => session('created_token'),
            'nameMax' => StoreApiTokenRequest::NAME_MAX,
            'docsUrl' => config('tracker.api_docs_url'),
            // Where an AI assistant connects with the same token; nowhere when the operator closed it.
            'mcpUrl' => config('tracker.mcp_enabled') === true ? route('api.mcp') : null,
        ]);
    }

    public function store(#[CurrentUser] User $viewer, StoreApiTokenRequest $request, IssueApiToken $issue): RedirectResponse
    {
        return back()->with('created_token', $issue->execute($viewer, $request->name(), $request->abilities(), $request->expiresAt()));
    }

    public function destroy(PersonalAccessToken $token, RevokeApiToken $revoke): RedirectResponse
    {
        Gate::authorize('delete', $token);

        $revoke->execute($token);

        return back();
    }
}
