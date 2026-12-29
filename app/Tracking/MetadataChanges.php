<?php

namespace App\Tracking;

use App\Accounts\Preferences\NotificationEvent;
use App\Accounts\Preferences\PreferenceKeys;
use App\Catalog\DatePrecision;
use App\Catalog\ItemMetadata;
use App\Catalog\Matching;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleStore;
use App\Models\MediaItem;
use App\Notifications\Events\DateChanged;
use App\Notifications\Events\RelatedAnnounced;
use App\Notifications\Events\SeasonAnnounced;
use App\Notifications\Events\ShowStatus;
use App\Notifications\Events\TitleChanged;
use App\Notifications\MediaEventPayload;
use App\Support\Numbers;
use App\Tracking\Data\TitleSnapshot;
use App\Tracking\Releases\RelatedReleases;
use App\Tracking\Settings\DeclaresTypeOptions;
use App\Tracking\Settings\TypeOption;

/**
 * Diff-based media events around a metadata refresh: the caller snapshots a
 * root before TitleStore::refresh() and diffs after. Detected
 * here: a title not yet out taking a new name, a moved (or first-announced)
 * release date still in the future, a show status change and a newly
 * announced season, which takes in the status change that only says the show
 * is back; a show's coming episodes moved or pulled ({@see EpisodeMoves}); for
 * a game, its DLC, remakes and
 * remasters still to come, newly listed or moved. Date-REACHED events (aired
 * episodes, premieres) are not diffs — the daily notify-releases task derives
 * them from the same engine as the calendar.
 */
final readonly class MetadataChanges implements DeclaresTypeOptions
{
    public function __construct(
        private MediaTypeRegistry $types,
        private RelatedReleases $related,
        private EpisodeMoves $episodes,
    ) {}

    /**
     * A show has a status and seasons to come; a game
     * whose provider lists its DLC, remakes and remasters has those to be
     * announced. A moved date is news for every kind of title, so it is not
     * a type's own.
     */
    public function typeOptions(MediaTypeDefinition $type): array
    {
        $options = [];

        if ($type->hasSeasons()) {
            $options[] = TypeOption::on(
                key: 'status',
                label: 'settings.show_status_and_new_seasons',
                description: 'settings.a_tracked_show_gets_a_new',
                phrase: 'settings.phrase_show_status',
                surfaces: [Surface::Notifications],
                preference: fn (): string => PreferenceKeys::notifies(NotificationEvent::ShowStatus),
            );
        }

        if ($this->related->serves($type)) {
            $options[] = TypeOption::on(
                key: 'related_announced',
                label: 'settings.new_dlc_remakes_and_remasters',
                description: 'settings.announced_for_a_tracked_game',
                phrase: 'settings.phrase_related_announced',
                surfaces: [Surface::Notifications],
                preference: fn (): string => PreferenceKeys::notifies(NotificationEvent::RelatedAnnounced),
            );
        }

        return $options;
    }

    public function snapshot(MediaItem $root): TitleSnapshot
    {
        return new TitleSnapshot(
            title: $root->titleIn(MediaItemSummaries::locale()),
            titleLanguage: $root->titleLanguageIn(MediaItemSummaries::locale()),
            releaseDate: $root->release_date?->toDateString(),
            releaseDatePrecision: $root->release_date_precision,
            status: $this->status($root),
            seasons: $this->seasons($root),
            related: $this->relatedDates($root),
            episodes: $this->episodes->window($root),
        );
    }

    /**
     * Events for a freshly refreshed root against its snapshot — payloads
     * without an audience (the caller resolves users and event preferences).
     *
     * @return list<MediaEventPayload>
     */
    public function diff(MediaItem $root, TitleSnapshot $before): array
    {
        $events = [];

        if ($this->isRenamed($root, $before)) {
            $events[] = TitleChanged::of($root, $before->title);
        }

        $date = $root->release_date?->toDateString();
        $precision = $root->release_date_precision;
        // A vanished date is provider noise, not news.
        if ($date !== null && $this->isDateNews($date, $precision, $before->releaseDate, $before->releaseDatePrecision)) {
            $events[] = DateChanged::of($root, $before->releaseDate, $before->releaseDatePrecision);
        }

        $seasons = $this->seasons($root);
        $maxSeason = $seasons[0] ?? null;
        $newSeason = $maxSeason !== null && isset($before->seasons[0])
            && count($seasons) > count($before->seasons) && $maxSeason > $before->seasons[0];
        $status = $this->status($root);

        // A renewed show comes back with its next season: the season says
        // it, and the status turning to running is the same news. A status
        // that says anything else is its own.
        $cameBack = $newSeason && $root->status?->isRunning() === true;

        if ($status !== null && $before->status !== null && $status !== $before->status && ! $cameBack) {
            $events[] = ShowStatus::of($root, $status, $before->status);
        }

        if ($newSeason) {
            $events[] = SeasonAnnounced::of($root, $maxSeason, $cameBack ? $root->status : null);
        }

        $moved = $this->episodes->changes($root, $before->episodes);

        return [...$events, ...($moved === null ? [] : [$moved]), ...$this->relatedEvents($root, $before->related)];
    }

    /**
     * A game's DLC, remakes and remasters still to come: one listed for the
     * first time is announced, one already listed whose date moved or
     * sharpened is a moved date, as the game's own would be. A game whose
     * provider had never listed them before has nothing to compare: every
     * one of them would read as just announced.
     *
     * @param  array<string, array{date: string, precision: DatePrecision}>|null  $before
     * @return list<MediaEventPayload>
     */
    private function relatedEvents(MediaItem $root, ?array $before): array
    {
        if ($before === null) {
            return [];
        }

        $events = [];

        foreach (ItemMetadata::fromStored($root->metadata)->relatedReleases ?? [] as $release) {
            $was = $before[$release->ref] ?? null;

            if ($was === null && $release->precision->isStillAhead($release->date, today()->toDateString())) {
                $events[] = RelatedAnnounced::of($root, $release);
            } elseif ($was !== null && $this->isDateNews($release->date, $release->precision, $was['date'], $was['precision'])) {
                $events[] = DateChanged::ofRelated($root, $release, $was['date'], $was['precision']);
            }
        }

        return $events;
    }

    /**
     * A new name for a title still to come, read in the language of the
     * event's card and from the same language version as before: a
     * translation arriving is not a rename, nor is a name only spelled
     * differently (case, spacing and punctuation, by the matcher's rule).
     * Renaming something already out is the catalog tidying up, not news.
     */
    private function isRenamed(MediaItem $root, TitleSnapshot $before): bool
    {
        $title = $root->titleIn(MediaItemSummaries::locale());

        if ($root->titleLanguageIn(MediaItemSummaries::locale()) !== $before->titleLanguage || trim($title) === '' || trim($before->title) === '') {
            return false;
        }

        if (Matching::sameTitle($title, $before->title)) {
            return false;
        }

        $date = $root->release_date?->toDateString();

        return $date === null || $root->release_date_precision->isStillAhead($date, today()->toDateString());
    }

    /**
     * A first-announced, moved or sharpened date ("2028" becoming a day) —
     * the same day read as vaguer is our reading catching up with what the
     * provider always meant ("2028" was never 31 December) — while it is
     * still ahead. A provider correcting when something came out years ago is
     * housekeeping, and announcing it would be the app inventing news out of
     * a metadata fix. Today counts as ahead: the release is happening.
     */
    private function isDateNews(string $date, DatePrecision $precision, ?string $oldDate, DatePrecision $oldPrecision): bool
    {
        return ($date !== $oldDate || $precision->isFinerThan($oldPrecision)) && $precision->isStillAhead($date, today()->toDateString());
    }

    /**
     * The first date of each of a game's DLC, remakes and remasters, by ref;
     * null when its provider never listed them.
     *
     * @return array<string, array{date: string, precision: DatePrecision}>|null
     */
    private function relatedDates(MediaItem $root): ?array
    {
        $related = ItemMetadata::fromStored($root->metadata)->relatedReleases;

        if ($related === null) {
            return null;
        }

        $dates = [];

        foreach ($related as $release) {
            $dates[$release->ref] = ['date' => $release->date, 'precision' => $release->precision];
        }

        return $dates;
    }

    private function status(MediaItem $root): ?string
    {
        return $this->types->get($root->type)->hasSeasons() ? $root->status?->value : null;
    }

    /** @return list<int> regular seasons, highest number first */
    private function seasons(MediaItem $root): array
    {
        $type = $this->types->get($root->type);
        if (! $type->hasSeasons()) {
            return [];
        }

        return Numbers::ints(MediaItem::query()->where('parent_id', $root->id)
            ->whereNull('gone_at')
            ->whereNotNull('number')
            ->when($type->specialsChildNumber !== null, fn ($query) => $query->where('number', '!=', $type->specialsChildNumber))
            ->orderByDesc('number')->pluck('number'));
    }
}
