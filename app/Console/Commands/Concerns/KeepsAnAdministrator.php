<?php

namespace App\Console\Commands\Concerns;

use App\Accounts\Administrators;
use App\Models\User;

/**
 * What a vide:user:* command that could take away the last administrator
 * who can sign in (deleting, demoting, blocking) says before it does: it
 * refuses unless given `--force`, and with it warns.
 */
trait KeepsAnAdministrator
{
    /** Whether the command may go on with $user; it has said why not when it may not. */
    protected function mayLoseAdministrator(Administrators $administrators, User $user): bool
    {
        if (! $administrators->isOnlyActive($user)) {
            return true;
        }

        if (! $this->option('force')) {
            $this->error("{$user->username} is the only administrator who can sign in. Make another account one first (vide:user:promote <user>), or run again with --force.");

            return false;
        }

        $this->warn("{$user->username} is the only administrator who can sign in: the instance is left without one until vide:user:promote makes another.");

        return true;
    }
}
