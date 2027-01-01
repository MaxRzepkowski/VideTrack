<?php

namespace App\Support\Database;

use App\Support\LikePattern;
use App\Support\StoredTime;
use App\Support\TitleOrder;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connectors\SQLiteConnector;
use LogicException;
use Pdo\Sqlite;

/** Register the library's text and time functions on each new handle, including reconnects. */
final class LibrarySqliteConnector extends SQLiteConnector
{
    /** @param array<string, mixed> $config */
    public function connect(array $config): Sqlite
    {
        $database = parent::connect($config);
        if (! $database instanceof Sqlite) {
            throw new LogicException('Expected an SQLite connection.');
        }

        $database->createFunction('title_fold', fn (?string $value): ?string => $value === null ? null : LikePattern::fold($value), 1, Sqlite::DETERMINISTIC);
        $database->createFunction('title_key', TitleOrder::key(...), 2, Sqlite::DETERMINISTIC);

        // SQLite has no IANA zones. Keep day-only entries on the reader's
        // calendar even when sorting or filtering before pagination.
        $database->createFunction('calendar_day_start', static function (string $stamp, string $zone): string {
            $start = new DateTimeImmutable(substr($stamp, 0, 10).' 00:00:00', new DateTimeZone($zone));

            return StoredTime::of($start)->toDateTimeString();
        }, 2);

        return $database;
    }
}
