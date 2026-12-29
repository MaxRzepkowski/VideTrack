<?php

namespace App\Accounts\Preferences;

use App\Enums\ReleaseDateMode;
use App\Enums\UpNextSort;
use BackedEnum;

/**
 * Every setting a user has and the value it takes until they choose one:
 * the list {@see UserPreferences} reads each setting against.
 */
final class PreferenceDefaults
{
    /**
     * Every setting and its default: a flag, a choice (its enum's default
     * case), a whole number or a text that stays null until the user picks one.
     *
     * @var array<string, bool|int|BackedEnum|null>
     */
    public const ALL = [
        'spoiler_protection' => false,
        // null = automatic: the browser's timezone.
        'timezone' => null,
        // What "automatic" resolved to in the browser, for work done in a queue.
        UserPreferences::DETECTED_TIMEZONE => null,
        'time_format' => TimeFormat::Auto,
        'week_start' => WeekStart::Auto,
        // null = automatic: the country of the UI language.
        'region' => null,
        'up_next_target' => UpNextTarget::Season,
        // The card of a title finished on the dashboard lingers until the user
        // leaves the page. Named for Up Next, where it began; renaming the key
        // would mean rewriting every saved preference.
        'up_next_keep_finished' => true,
        'up_next_sort' => UpNextSort::Remaining,
        'reading_cover' => ReadingCover::Issue,
        UserPreferences::WATCH_APP => null,

        // The tracking matrix: rows × surfaces, plus each surface's own
        // options. Notifications are quieter than the calendar: the paused
        // and dropped rows stay on in passive views but do not ping, and a
        // leaner countdown list leaves the dropped row out. A bell the user
        // rang or a Backlog spot still speaks for such a title, by its own row.
        'calendar_active' => true,
        'calendar_dropped' => true,
        'calendar_on_hold' => true,
        'calendar_watchlist' => true,
        'calendar_followed' => true,
        'calendar_creators' => true,
        'calendar_game_platforms' => true,
        'calendar_release_mode' => ReleaseDateMode::Both,
        'calendar_episode_image' => EpisodeImage::Backdrop,
        'calendar_events' => true,
        'calendar_game_addons' => true,
        'calendar_game_remakes' => true,
        'calendar_game_remasters' => true,
        'countdown_active' => true,
        'countdown_dropped' => false,
        'countdown_on_hold' => true,
        'countdown_watchlist' => true,
        'countdown_followed' => true,
        'countdown_creators' => true,
        'countdown_game_platforms' => false,
        'countdown_release_mode' => ReleaseDateMode::Both,
        'countdown_episode_image' => EpisodeImage::Backdrop,
        'countdown_events' => true,
        'countdown_game_addons' => true,
        'countdown_game_remakes' => true,
        'countdown_game_remasters' => true,
        'notifications_active' => true,
        'notifications_dropped' => false,
        'notifications_on_hold' => false,
        'notifications_watchlist' => true,
        'notifications_followed' => true,
        'notifications_creators' => true,
        'notifications_release_mode' => ReleaseDateMode::Both,
        'notifications_game_addons' => true,
        'notifications_game_remakes' => true,
        'notifications_game_remasters' => true,

        'notify_episodes' => true,
        'notify_issues' => true,
        'notify_premieres' => true,
        'notify_date_changes' => true,
        'notify_title_changes' => true,
        'notify_show_status' => true,
        'notify_person_titles' => true,
        'notify_company_titles' => true,
        'notify_collection_items' => true,
        'notify_related_announced' => false,
        'notify_removals' => true,
        'person_follow_scope' => PersonFollowScope::KnownFor,
        'company_follow_scope' => CompanyFollowScope::Both,

        // How fast the user reads, per hour in each unit a type is read in:
        // what turns pages, chapters and issues into an estimate of time.
        'reading_pace_pages' => 50,
        'reading_pace_chapters' => 12,
        'reading_pace_issues' => 6,
    ];
}
