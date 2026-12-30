<?php

namespace App\Support\Database;

use App\Support\LikePattern;
use App\Support\TitleOrder;
use Illuminate\Database\Connectors\SQLiteConnector;
use LogicException;
use Pdo\Sqlite;

/** SQLite's built-in LIKE and NOCASE only fold ASCII. Register on each new handle, including reconnects. */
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

        return $database;
    }
}
