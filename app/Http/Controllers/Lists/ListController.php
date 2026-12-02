<?php

namespace App\Http\Controllers\Lists;

use App\Actions\Media\BuildListPage;
use App\Http\Controllers\Controller;
use App\Models\MediaList;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The list pages. Their writes go through API v1 (`ui.lists.*`), as every
 * write of the library does.
 */
class ListController extends Controller
{
    /** The signed-in user's lists, which live on their profile; the short address stays for bookmarks and sign-in returns. */
    public function index(#[CurrentUser] User $viewer): RedirectResponse
    {
        return to_route('users.lists', ['user' => $viewer->username]);
    }

    /** The signed-in user's Backlog, which every account has from the start. */
    public function backlog(#[CurrentUser] User $viewer): RedirectResponse
    {
        return to_route('users.lists.show', ['user' => $viewer->username, 'list' => $viewer->watchlist()]);
    }

    /** A user's list under its owner; the route binds only the owner's own. */
    public function show(#[CurrentUser] User $viewer, User $user, MediaList $list, BuildListPage $page): Response
    {
        Gate::authorize('view', $list);

        return Inertia::render('lists/ListDetails', $page->execute($viewer, $list));
    }
}
