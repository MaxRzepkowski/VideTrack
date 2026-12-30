<?php

namespace App\Actions\Users;

use App\Actions\Media\ResolveNowPlaying;
use App\Actions\Media\ResolveUpNext;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\TypeCount;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Enums\MediaUserStatus;
use App\Enums\ProgressSort;
use App\Enums\SortDirection;
use App\Library\Data\PlayingEntry;
use App\Library\Data\UpNextEntry;
use App\Library\Data\UserMediaState;
use App\Library\LibraryStates;
use App\Library\WatchedShows;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\User;
use App\Support\TitleOrder;
use App\Users\Data\ProgressEntry;
use App\Users\Data\ProgressFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;

/**
 * The "in progress" panel of a user view: two shelves, what they are in the
 * middle of and what they paused. It reads no log at all — what someone is
 * in the middle of derives from the library projection — so it shares nothing with
 * the history / ratings / favorites pipeline.
 *
 * Progress and the next episode belong to the PROFILE user, while the card
 * action bars still reflect the viewer (`userStates`).
 */
final readonly class BuildProgressPanel
{
    public function __construct(
        private WatchedShows $shows,
        private LibraryStates $states,
        private ResolveNowPlaying $nowPlaying,
        private ResolveUpNext $upNext,
        private MediaTypeRegistry $types,
        private MediaItemSummaries $cards,
        private ProgressTotals $totals,
    ) {}

    /**
     * @return array{entries: list<ProgressEntry>, types: list<TypeCount>, filters: array<string, string|null>, userStates: array<string, mixed>}
     */
    public function execute(User $viewer, User $user, ProgressFilters $filters): array
    {
        $watched = $this->shows->of($user);

        $summaries = $watched
            ->map(fn (MediaItem $root) => MediaItemSummaries::summary($root))
            ->values();

        $playing = collect($this->nowPlaying->execute($user));
        $series = $playing
            ->filter(fn (PlayingEntry $entry): bool => $this->types->get($entry->media->type)->childType !== null)
            ->map(fn (PlayingEntry $entry): MediaSummary => $entry->media);
        $profileStates = $this->states->resolve($user, $summaries->concat($series));

        $held = $this->heldStates($user);

        // A show being watched IS the episode it is up to — the shelves carry
        // the dashboard's card, not the series. Both shelves resolve in one
        // pass; on-hold shows are kept out of Up Next by their state row, so
        // their roots have to be handed over explicitly.
        $episodes = collect($this->upNext->execute($user, $watched->concat($held->map(fn (MediaUserState $state) => $state->mediaItem))))
            ->keyBy(fn (UpNextEntry $entry) => $entry->show->key());

        $entries = $summaries
            ->map(function (MediaSummary $summary) use ($profileStates, $episodes): ?ProgressEntry {
                $state = $profileStates[$summary->key()] ?? null;

                if ($state === null || ! $state->inProgress) {
                    return null;
                }

                return new ProgressEntry(
                    media: $summary,
                    at: $state->watchedAt,
                    section: MediaUserStatus::InProgress,
                    state: $state,
                    upNext: $episodes[$summary->key()] ?? null,
                );
            })
            ->filter();

        $counted = $playing->map(fn (PlayingEntry $entry): ProgressEntry => new ProgressEntry(
            media: $entry->media,
            at: $entry->at,
            section: MediaUserStatus::InProgress,
            state: $profileStates[$entry->media->key()] ?? null,
            playing: $entry,
        ));

        $all = $entries->concat($counted)->sortByDesc(fn (ProgressEntry $entry): ?int => $this->moment($entry->at))->values()
            ->concat($this->onHoldEntries($user, $held, $episodes))
            ->all();

        // Counted before the search, so the numbers describe the whole set
        // rather than the current query; only what is on the shelves.
        $counts = [];

        foreach ($all as $entry) {
            $counts[$entry->media->type] = ($counts[$entry->media->type] ?? 0) + 1;
        }

        $type = $filters->type !== null && isset($counts[$filters->type]) ? $filters->type : null;

        $filtered = array_values(array_filter(
            $all,
            fn (ProgressEntry $entry) => ($type === null || $entry->media->type === $type)
                && ($filters->status === null || $entry->section === $filters->status)
                && ($filters->q === null || $this->matches($entry, $filters->q)),
        ));

        $this->sort($filtered, $filters);

        // The episode cards act on the episode, so the viewer's state for it
        // has to travel along with the shelf's own media.
        $shown = array_filter(array_map(fn (ProgressEntry $entry) => $entry->upNext?->episode, $filtered));

        return [
            'entries' => $filtered,
            'types' => TypeCount::inOrder($counts, $this->types),
            'filters' => [
                'type' => $type,
                'status' => $filters->status?->value,
                'q' => $filters->q,
                'sort' => $filters->sort->value,
                'dir' => $filters->dir->value,
            ],
            'userStates' => $this->states->resolve(
                $viewer,
                [...array_map(fn (ProgressEntry $entry) => $entry->media, $filtered), ...array_values($shown)],
            ),
        ];
    }

    /**
     * A search hits the show's title as well as the episode the card carries,
     * so typing a series name finds the card standing for it.
     */
    private function matches(ProgressEntry $entry, string $query): bool
    {
        $candidates = [$entry->media->title, $entry->upNext?->episode->title];

        foreach ($candidates as $candidate) {
            if ($candidate !== null && mb_stripos($candidate, $query) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * An entry's last activity as an instant. Shows and games write it in
     * different offsets (the app's zone, UTC), so their strings do not sort.
     */
    private function moment(?string $at): ?int
    {
        return $at === null ? null : CarbonImmutable::parse($at)->getTimestamp();
    }

    /**
     * Each axis compares in its own natural direction — freshest, least left,
     * A→Z — and 'desc' turns the result around, the way every other listing
     * view reads its direction toggle.
     *
     * @param  list<ProgressEntry>  $entries
     */
    private function sort(array &$entries, ProgressFilters $filters): void
    {
        $locale = App::getLocale();

        usort($entries, fn (ProgressEntry $a, ProgressEntry $b): int => match ($filters->sort) {
            ProgressSort::Title => TitleOrder::key($a->media->title, $locale) <=> TitleOrder::key($b->media->title, $locale),
            ProgressSort::Remaining => $this->compareShares($a->remainingShare(), $b->remainingShare()),
            // Newest first, the ones never touched last.
            ProgressSort::Activity => [$b->at !== null, $this->moment($b->at)] <=> [$a->at !== null, $this->moment($a->at)],
        });

        if ($filters->dir === SortDirection::Desc) {
            $entries = array_reverse($entries);
        }
    }

    private function compareShares(?float $a, ?float $b): int
    {
        return match (true) {
            $a === null && $b === null => 0,
            $a === null => 1,
            $b === null => -1,
            default => $a <=> $b,
        };
    }

    /**
     * Every paused open attempt of the profile user.
     *
     * @return Collection<int, MediaUserState>
     */
    private function heldStates(User $user): Collection
    {
        return MediaUserState::query()
            ->where('user_id', $user->id)
            ->where('status', MediaUserStatus::OnHold)
            ->whereHas('mediaItem', fn (Builder $query) => $query->whereIn('type', $this->types->rootCodes()))
            ->with('mediaItem')
            ->latest('updated_at')
            ->get()
            ->values();
    }

    /**
     * The "on hold" shelf, with the same counters and episode cards the
     * in-progress ones carry.
     *
     * @param  Collection<int, MediaUserState>  $held
     * @param  Collection<string, UpNextEntry>  $episodes  up-next entries keyed "type:ref" of the show
     * @return list<ProgressEntry>
     */
    private function onHoldEntries(User $user, Collection $held, Collection $episodes): array
    {
        $states = $held->values()->all();
        $summaries = array_map(fn (MediaUserState $state): MediaSummary => $this->cards->withProgress($state->mediaItem), $states);
        $heldStates = $this->states->resolve($user, $summaries);
        $entries = [];

        foreach ($states as $index => $state) {
            $summary = $summaries[$index];
            $resolved = $heldStates[$summary->key()] ?? UserMediaState::untouched();

            $entries[] = new ProgressEntry(
                media: $summary,
                at: $state->updated_at?->toIso8601String(),
                section: MediaUserStatus::OnHold,
                state: $resolved,
                upNext: $episodes[$summary->key()] ?? null,
                heldShare: $this->totals->remainingShare($state->mediaItem, $resolved->progress),
            );
        }

        return $entries;
    }
}
