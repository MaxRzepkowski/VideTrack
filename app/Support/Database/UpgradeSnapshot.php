<?php

namespace App\Support\Database;

use ErrorException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\File;

/** Only a finished copy may take a place among the restore points. */
final class UpgradeSnapshot
{
    /** @throws BackupFailed */
    public static function write(Connection $database, string $snapshot, string $marker): void
    {
        $part = $snapshot.'.part';

        try {
            // Reserve this name before checking the destination. Two starts
            // in the same second must not replace one another's copy.
            $handle = fopen($part, 'x');
            if ($handle === false) {
                throw new BackupFailed('Cannot reserve the upgrade snapshot.');
            }

            try {
                fclose($handle);
                if (File::exists($snapshot)) {
                    throw new BackupFailed('An upgrade snapshot already exists for this second.');
                }

                chmod($part, SqliteFile::OWNER_ONLY);
                $database->statement('VACUUM INTO ?', [$part]);

                // A start interrupted before the rename has no published
                // snapshot and cannot have started migrating yet.
                $name = basename($snapshot);
                if (File::put($marker, $name) !== strlen($name) || ! File::move($part, $snapshot)) {
                    throw new BackupFailed('Cannot publish the upgrade snapshot.');
                }
            } finally {
                File::delete($part);
            }
        } catch (QueryException|ErrorException $e) {
            throw new BackupFailed('The upgrade snapshot could not be written.', previous: $e);
        }
    }
}
