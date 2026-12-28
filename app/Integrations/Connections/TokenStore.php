<?php

namespace App\Integrations\Connections;

use App\Models\ServiceConnection;
use Illuminate\Support\Facades\DB;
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
        $current = $this->sameGrant($connection->fresh(), $connection);
        $connection->setRawAttributes($current->getAttributes(), true);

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
        DB::transaction(function () use ($connection, $tokens): void {
            $current = ServiceConnection::query()->lockForUpdate()->find($connection->id);
            $this->sameGrant($current, $connection);
            $connection->update(['credentials' => [...$connection->credentials, ...$tokens]]);
        });
    }

    /** A refresh can be in flight while the user connects a different account. */
    private function sameGrant(?ServiceConnection $current, ServiceConnection $expected): ServiceConnection
    {
        if ($current === null || $current->grant_id !== $expected->grant_id) {
            throw new ConnectionExpired('import.connect_your_account_first');
        }

        return $current;
    }
}
