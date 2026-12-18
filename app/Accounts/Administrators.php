<?php

namespace App\Accounts;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Who runs the instance. An instance keeps at least one administrator who
 * can sign in: without one, nobody sees what needs attention on the
 * Instance page, and only a command in the container makes a new one.
 */
final readonly class Administrators
{
    /**
     * Whether $user is the one administrator left who can sign in, so losing
     * the account, its role or its sign-in would leave the instance without
     * one. A blocked administrator does not count: they cannot sign in.
     */
    public function isOnlyActive(User $user): bool
    {
        return $user->isAdmin() && ! $user->isBlocked() && ! User::query()
            ->where('role', UserRole::Admin)
            ->whereNull('blocked_at')
            ->whereKeyNot($user->id)
            ->exists();
    }
}
