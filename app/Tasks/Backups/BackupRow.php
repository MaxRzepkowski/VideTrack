<?php

namespace App\Tasks\Backups;

/** What the backups' row tells, line by line. */
enum BackupRow: string
{
    case Database = 'database';
    case Accounts = 'accounts';
    case Last = 'last';
    case Directory = 'directory';
    case Disk = 'disk';

    /** A translation key: what the row calls the line. */
    public function label(): string
    {
        return match ($this) {
            self::Database => 'tasks.backup_database',
            self::Accounts => 'tasks.backup_accounts',
            self::Last => 'tasks.backup_last',
            self::Directory => 'tasks.backup_directory',
            self::Disk => 'tasks.backup_disk',
        };
    }
}
