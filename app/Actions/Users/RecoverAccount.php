<?php

namespace App\Actions\Users;

use App\Accounts\PasswordLogin;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives a lost account a new password: the forgotten-password form and
 * `vide:user:reset-password` alike. Whoever held the account before keeps
 * nothing: the new hash ends every session (AuthenticateSession compares
 * it), a new remember token voids "remember me" cookies, and API tokens and
 * connected identity providers go, since either could have been added by
 * whoever took the account. A password changed in the settings keeps them:
 * both lists are in the settings next to it.
 *
 * Where no password opens the instance, the identities are its only way in,
 * so they stay.
 */
final readonly class RecoverAccount
{
    public function __construct(private PasswordLogin $passwordLogin) {}

    /** @return int how many identities were disconnected */
    public function execute(User $user, string $password): int
    {
        return DB::transaction(function () use ($user, $password): int {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();

            $user->tokens()->delete();

            return $this->passwordLogin->isWayInFor($user) ? Numbers::int($user->identities()->delete()) ?? 0 : 0;
        });
    }
}
