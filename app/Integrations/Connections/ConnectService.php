<?php

namespace App\Integrations\Connections;

use App\Integrations\Connections\Data\ConnectionGrant;
use App\Models\ServiceConnection;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Keeps a fresh grant as the user's connection to the service, replacing
 * whatever they had with it. The read position is dropped — it may belong
 * to another account — so the next run reads everything again, which the
 * idempotent import makes harmless. The auto-import choice survives a
 * reconnect.
 */
final readonly class ConnectService
{
    public function execute(User $user, string $service, ConnectionGrant $grant): ServiceConnection
    {
        $identity = ['user_id' => $user->id, 'service' => $service];
        $grantFields = [
            'grant_id' => (string) Str::uuid(),
            'credentials' => $grant->credentials,
            'settings' => $grant->settings,
            'state' => null,
            'status' => ConnectionStatus::Active,
            'account_label' => $grant->accountLabel,
            'last_imported_at' => null,
            'last_error' => null,
        ];

        // Always write the reset fields, even when they looked empty before
        // a concurrent import finished. The model encrypts the credentials.
        $connection = new ServiceConnection([...$identity, ...$grantFields]);
        ServiceConnection::query()->upsert([$connection->getAttributes()], array_keys($identity), array_keys($grantFields));

        return ServiceConnection::query()->where($identity)->firstOrFail();
    }
}
