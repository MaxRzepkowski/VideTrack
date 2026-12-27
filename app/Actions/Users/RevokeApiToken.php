<?php

namespace App\Actions\Users;

use Laravel\Sanctum\PersonalAccessToken;

/** A token taken back: whatever held it is turned away from its next request on. */
final readonly class RevokeApiToken
{
    public function execute(PersonalAccessToken $token): void
    {
        $token->delete();
    }
}
