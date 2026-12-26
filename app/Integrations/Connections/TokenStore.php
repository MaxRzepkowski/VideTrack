<?php

namespace App\Integrations\Connections;

use App\Models\ServiceConnection;
use LogicException;

/**
 * Where a connection's OAuth tokens live between requests. A refresh by one
 * worker invalidates every other copy of the token, so a client reads the
 * stored one again before deciding to refresh, and saves what it got.
 */
final class TokenStore
{
    /** The access token as stored right now, not as this copy of the row remembers it. */
    public function storedAccessToken(ServiceConnection $connection): string
    {
        $connection->refresh();

        return $this->accessToken($connection);
    }

    /** The access token this copy of the row holds; a connection made by a grant always has one. */
    public function accessToken(ServiceConnection $connection): string
    {
        return $connection->credential('access_token') ?? throw new LogicException("A {$connection->service} connection without its access token.");
    }

    /**
     * @param  array<string, string|int>  $tokens
     */
    public function save(ServiceConnection $connection, array $tokens): void
    {
        $connection->update(['credentials' => [...$connection->credentials, ...$tokens]]);
    }
}
