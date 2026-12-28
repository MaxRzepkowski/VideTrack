<?php

namespace App\Integrations\Import;

use App\Integrations\Import\Data\ImportInput;
use App\Models\ServiceConnection;
use App\Support\ServiceRejected;

/** Each read must still refer to the profile and starting position the job was queued for. */
final class ImportConnections
{
    public static function forReading(ImportInput $input): ?ServiceConnection
    {
        $connection = $input->connectionId === null ? null : ServiceConnection::query()->with('user')->find($input->connectionId);

        return $input->matches($connection) ? $connection : null;
    }

    public static function ensureCurrent(ImportInput $input, int $userId): void
    {
        if (self::changed($input, $userId)) {
            throw new ServiceRejected('import.run_connection_changed');
        }
    }

    public static function changed(ImportInput $input, ?int $userId): bool
    {
        return $input->kind === ImportInputKind::Connection
            && ! $input->matches(ServiceConnection::query()->where('user_id', $userId)->find($input->connectionId));
    }
}
