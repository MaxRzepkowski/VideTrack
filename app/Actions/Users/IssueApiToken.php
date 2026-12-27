<?php

namespace App\Actions\Users;

use App\Models\User;
use Carbon\CarbonImmutable;

/** A new key to the user's own library through the REST API. */
final readonly class IssueApiToken
{
    /**
     * @param  list<string>  $abilities
     * @return string the token itself, readable only now: the database keeps its hash
     */
    public function execute(User $user, string $name, array $abilities, ?CarbonImmutable $expiresAt): string
    {
        return $user->createToken($name, $abilities, $expiresAt)->plainTextToken;
    }
}
