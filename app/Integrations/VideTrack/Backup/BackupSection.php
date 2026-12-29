<?php

namespace App\Integrations\VideTrack\Backup;

/**
 * The sections of a backup, in the order the file holds them and a restore
 * reads them: the account before its library, a cycle's start before the
 * viewings in it.
 */
enum BackupSection: string
{
    case Profile = 'profile';
    case Preferences = 'preferences';
    case Cycles = 'cycles';
    case UndatedIssueReads = 'undated_issue_reads';
    case Plays = 'plays';
    case Ratings = 'ratings';
    case Favorites = 'favorites';
    case Statuses = 'statuses';
    case Lists = 'lists';
    case Follows = 'follows';
    case HiddenEvents = 'hidden_events';

    /** How the import page names the section. */
    public function label(): string
    {
        return match ($this) {
            self::Profile => __('import.backup_profile'),
            self::Preferences => __('import.backup_preferences'),
            self::Cycles => __('import.backup_cycles'),
            self::UndatedIssueReads => __('import.backup_undated_issue_reads'),
            self::Follows => __('import.backup_follows'),
            self::HiddenEvents => __('import.backup_hidden_events'),
            self::Plays => __('common.history'),
            self::Ratings => __('common.ratings'),
            self::Favorites => __('common.favorites'),
            self::Statuses => __('import.backup_statuses'),
            self::Lists => __('common.lists'),
        };
    }
}
