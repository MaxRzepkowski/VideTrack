<?php

namespace App\Accounts\Preferences;

use App\Catalog\MatureContent;
use App\Catalog\MediaTypeRegistry;
use App\Enums\UpNextSort;
use App\Integrations\WatchApps\WatchAppRegistry;
use App\Support\Numbers;
use App\Tracking\Settings\TypePanels;
use App\Tracking\Surface;
use App\Tracking\TrackingSource;
use Illuminate\Validation\Rule;

/**
 * What each setting takes, for every way a setting comes in: the settings
 * pages and a restored backup are held to the same rules, and stored alike.
 */
final readonly class PreferenceRules
{
    public function __construct(
        private TypePanels $panels,
        private MediaTypeRegistry $types,
        private MatureContentOptions $mature,
        private WatchAppRegistry $watchApps,
    ) {}

    /**
     * The settings pages offer only active modules. A backup may also
     * carry their switches and choices while they are switched off.
     *
     * @return array<string, list<mixed>>
     */
    public function forBackup(): array
    {
        $rules = $this->rules();
        // An empty list turns off a surface. A type without a surface
        // has no choice to restore and must not claim a later one.
        $rules[UserPreferences::TYPE_SOURCES.'.*'][] = 'min:1';

        foreach (PreferenceDefaults::ALL as $key => $default) {
            if (is_bool($default)) {
                $rules[$key] ??= ['sometimes', 'boolean'];
            }
        }

        return [
            ...$rules,
            UserPreferences::TYPE_SOURCES => ['sometimes', 'array:'.implode(',', $this->types->restorableRoots())],
            ...$this->matureContentRules($this->mature->restorableLevels()),
        ];
    }

    /**
     * Every setting is `sometimes`: two settings pages (Preferences,
     * Tracking) share one endpoint, each sending only its own keys.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'spoiler_protection' => ['sometimes', 'boolean'],
            // Empty = automatic (the browser's timezone).
            'timezone' => ['sometimes', 'nullable', 'string', 'timezone:all'],
            // auto = follow the UI locale's hour cycle.
            'time_format' => ['sometimes', 'string', Rule::enum(TimeFormat::class)],
            // auto = follow the UI locale's own week (Monday in Poland, Sunday
            // in the US); the calendar's month grid starts its weeks on it.
            'week_start' => ['sometimes', 'string', Rule::enum(WeekStart::class)],
            // Tracking matrix: sources × {calendar, countdown, notifications}.
            'calendar_active' => ['sometimes', 'boolean'],
            'calendar_dropped' => ['sometimes', 'boolean'],
            'calendar_on_hold' => ['sometimes', 'boolean'],
            'calendar_watchlist' => ['sometimes', 'boolean'],
            'calendar_followed' => ['sometimes', 'boolean'],
            'calendar_creators' => ['sometimes', 'boolean'],
            // Which image an episode shows in the calendar.
            'calendar_episode_image' => ['sometimes', 'string', Rule::enum(EpisodeImage::class)],
            'countdown_active' => ['sometimes', 'boolean'],
            'countdown_dropped' => ['sometimes', 'boolean'],
            'countdown_on_hold' => ['sometimes', 'boolean'],
            'countdown_watchlist' => ['sometimes', 'boolean'],
            'countdown_followed' => ['sometimes', 'boolean'],
            'countdown_creators' => ['sometimes', 'boolean'],
            'notifications_active' => ['sometimes', 'boolean'],
            'notifications_dropped' => ['sometimes', 'boolean'],
            'notifications_on_hold' => ['sometimes', 'boolean'],
            'notifications_watchlist' => ['sometimes', 'boolean'],
            'notifications_followed' => ['sometimes', 'boolean'],
            'notifications_creators' => ['sometimes', 'boolean'],
            // Which event kinds create notifications, besides those of a kind of title.
            'notify_premieres' => ['sometimes', 'boolean'],
            'notify_date_changes' => ['sometimes', 'boolean'],
            'notify_title_changes' => ['sometimes', 'boolean'],
            'notify_person_titles' => ['sometimes', 'boolean'],
            'notify_company_titles' => ['sometimes', 'boolean'],
            'notify_collection_items' => ['sometimes', 'boolean'],
            'notify_removals' => ['sometimes', 'boolean'],
            // Which departments of a followed person feed auto-follows.
            'person_follow_scope' => ['sometimes', 'string', Rule::enum(PersonFollowScope::class)],
            // Which roles of a followed company feed auto-follows.
            'company_follow_scope' => ['sometimes', 'string', Rule::enum(CompanyFollowScope::class)],
            // Which image an episode shows on the countdowns page.
            'countdown_episode_image' => ['sometimes', 'string', Rule::enum(EpisodeImage::class)],
            // An ISO 3166-1 country; empty = automatic (derived from the UI locale).
            'region' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            // Where an "Up Next" card navigates when clicked.
            'up_next_target' => ['sometimes', 'string', Rule::enum(UpNextTarget::class)],
            // Whether the card of a title finished on the dashboard lingers until you leave the page.
            'up_next_keep_finished' => ['sometimes', 'boolean'],
            // How the dashboard's in-progress sections are ordered.
            'up_next_sort' => ['sometimes', 'string', Rule::enum(UpNextSort::class)],
            'reading_cover' => ['sometimes', 'string', Rule::enum(ReadingCover::class)],
            // The app the play button opens titles in; empty = the button is off.
            UserPreferences::WATCH_APP => ['sometimes', 'nullable', 'string', Rule::in($this->watchApps->codes())],
            // How many of each unit the user reads in an hour, for the estimated reading time.
            'reading_pace_pages' => ['sometimes', 'integer', 'min:1', 'max:'.UserPreferences::READING_PACE_MAX],
            'reading_pace_chapters' => ['sometimes', 'integer', 'min:1', 'max:'.UserPreferences::READING_PACE_MAX],
            'reading_pace_issues' => ['sometimes', 'integer', 'min:1', 'max:'.UserPreferences::READING_PACE_MAX],
            // What only some kinds of title have (a film's two dates, a game's
            // platforms, a series' episodes), as the code reading it declares.
            ...array_map(
                fn (?array $choices): array => $choices === null ? ['sometimes', 'boolean'] : ['sometimes', 'string', Rule::in($choices)],
                $this->panels->preferences(),
            ),
            // The kinds of title with sources of their own, sent whole: a kind
            // left out follows the defaults again. The views share one switch,
            // so the calendar and the countdowns come together.
            UserPreferences::TYPE_SOURCES => ['sometimes', 'array:'.implode(',', $this->types->rootCodes())],
            UserPreferences::TYPE_SOURCES.'.*' => ['array:'.implode(',', array_column(Surface::cases(), 'value'))],
            ...$this->surfaceRules(),
            ...$this->matureContentRules($this->mature->levels()),
            // A row twice in one list reads once; `distinct` would compare every list with every other.
            UserPreferences::TYPE_SOURCES.'.*.*.*' => [Rule::enum(TrackingSource::class)],
        ];
    }

    /**
     * Validated settings as the preferences store them: flags as booleans,
     * numbers as integers, a country in capitals. A setting's kind is its
     * default's.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function stored(array $validated): array
    {
        foreach ($validated as $key => $value) {
            $default = PreferenceDefaults::ALL[$key] ?? null;

            if (is_bool($default)) {
                $validated[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_int($default)) {
                $validated[$key] = Numbers::int($value);
            }
        }

        if (is_string($validated['region'] ?? null)) {
            $validated['region'] = strtoupper($validated['region']);
        }

        return $validated;
    }

    /**
     * A level for each provider that takes one, among the levels it tells
     * apart; the page sends them together.
     *
     * @param  array<string, non-empty-list<MatureContent>>  $levels
     * @return array<string, list<mixed>>
     */
    private function matureContentRules(array $levels): array
    {
        if ($levels === []) {
            return [UserPreferences::MATURE_CONTENT => ['prohibited']];
        }

        $rules = [UserPreferences::MATURE_CONTENT => ['sometimes', 'array:'.implode(',', array_keys($levels))]];

        foreach ($levels as $provider => $taken) {
            $rules[UserPreferences::MATURE_CONTENT.'.'.$provider] = ['string', Rule::in(array_map(fn (MatureContent $level): string => $level->value, $taken))];
        }

        return $rules;
    }

    /**
     * Each surface's rows, a list no longer than the rows there are; the
     * views come together, as their one switch sends them.
     *
     * @return array<string, list<string>>
     */
    private function surfaceRules(): array
    {
        $rules = [];
        $views = Surface::views();

        foreach (Surface::cases() as $surface) {
            $partners = array_map(
                fn (Surface $view): string => 'present_with:'.UserPreferences::TYPE_SOURCES.'.*.'.$view->value,
                $surface->isView() ? array_values(array_filter($views, fn (Surface $view): bool => $view !== $surface)) : [],
            );

            $rules[UserPreferences::TYPE_SOURCES.'.*.'.$surface->value] = [...$partners, 'list', 'max:'.count(TrackingSource::cases())];
        }

        return $rules;
    }
}
