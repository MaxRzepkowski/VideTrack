<?php

namespace App\Http\Controllers\Users;

use App\Actions\Media\BuildWatchStats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Users\FavoritesShelf;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class UserProfileController extends Controller
{
    use Concerns\SharesProfileHeader;

    public function __invoke(
        #[CurrentUser] User $viewer,
        User $user,
        BuildWatchStats $stats,
        FavoritesShelf $favorites,
    ): Response {
        Gate::authorize('view', $user);

        return Inertia::render('users/UserProfile', [
            ...$this->profileHeader($viewer, $user),
            'favoritesCount' => $user->favorites()->count(),
            'favorites' => $favorites->of($user),
            // The same tiles the dashboard opens with, counted for the user
            // whose profile this is — a visitor reads their numbers, not their
            // own.
            'stats' => $stats->execute($user),
        ]);
    }
}
