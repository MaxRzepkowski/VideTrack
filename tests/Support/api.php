<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/** A user calling the API (and the MCP server) with a token that carries `$abilities`. */
function apiUser(array $abilities = ['read', 'write']): User
{
    $user = User::factory()->create();
    Sanctum::actingAs($user, $abilities);

    return $user;
}
