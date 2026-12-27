<?php

namespace App\Actions\Integrations;

use App\Models\ServiceConnection;

/** Whether this account is read by itself, at its source's pace, or only when the user starts the import. */
final readonly class SetAutoImport
{
    public function execute(ServiceConnection $connection, bool $enabled): void
    {
        $connection->update(['auto_import' => $enabled]);
    }
}
