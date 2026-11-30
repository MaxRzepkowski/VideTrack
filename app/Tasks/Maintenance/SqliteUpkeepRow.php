<?php

namespace App\Tasks\Maintenance;

/** What the SQLite upkeep's row tells, line by line. */
enum SqliteUpkeepRow: string
{
    case File = 'file';
    case Unused = 'unused';
    case Log = 'log';
    case Statistics = 'statistics';
    case Compaction = 'compaction';

    /** A translation key: what the row calls the line. */
    public function label(): string
    {
        return match ($this) {
            self::File => 'tasks.sqlite_file',
            self::Unused => 'tasks.sqlite_unused',
            self::Log => 'tasks.sqlite_log',
            self::Statistics => 'tasks.sqlite_statistics',
            self::Compaction => 'tasks.sqlite_compaction',
        };
    }
}
