<?php

namespace App\Actions\Media;

use App\Accounts\UserCalendar;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\MediaSummary;
use App\Catalog\IssueCardCache;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Library\Data\PlayingEntry;
use App\Library\Data\UpNextOrderKeys;
use App\Library\IssuePreview;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\User;
use App\Support\TitleOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;

/**
 * The dashboard's playing and reading shelves, in the user's Up Next order.
 * A manual attempt moves when the user updates it. Reading a series moves
 * when an issue is logged, even without an open status on the series.
 */
final readonly class ResolveNowPlaying
{
    public function __construct(
        private MediaTypeRegistry $types,
        private MediaItemSummaries $cards,
        private ProgressTotals $totals,
        private IssueCardCache $issues,
        private IssuePreview $preview,
    ) {}

    /**
     * @param  list<IssueEntry>  $index  Complete order on a single volume or issue page.
     * @return list<PlayingEntry>
     */
    public function execute(User $user, ?MediaSummary $only = null, array $index = []): array
    {
        $codes = $issueSeries = [];

        foreach ($this->types->all() as $definition) {
            if ($only !== null && $only->type !== $definition->code) {
                continue;
            }
            if ($definition->progressUnit !== null) {
                $codes[] = $definition->code;
            }
            if ($definition->hasIssues()) {
                $issueSeries[] = $definition->code;
            }
        }

        if ($codes === []) {
            return [];
        }

        $today = UserCalendar::of($user)->today();
        $matches = static function (Builder $query) use ($only): void {
            if ($only !== null) {
                $query->where('provider_ref', $only->ref)->where('provider', $only->provider);
            }
        };
        $shelf = LibraryEntry::query()
            ->progressOf($user)
            ->whereHas('mediaItem', fn (Builder $query) => $query->whereIn('type', $codes)->where($matches))
            // A previously completed series can reopen when a future issue
            // goes on sale earlier. Only the cached preview can confirm that.
            ->when($issueSeries !== [], fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query
                ->where('library_entries.user_id', $user->id)
                ->whereColumn('library_entries.media_item_id', 'library_entries.root_id')
                ->whereNull('library_entries.status')->where('library_entries.watched', true)
                ->whereHas('mediaItem', fn (Builder $query) => $query->whereIn('type', $issueSeries)->where($matches)
                    ->when($index === [], fn (Builder $query) => $query->whereHas('listedChildren', fn (Builder $query) => $query->notYetAired($today))))))
            ->addSelect(['library_entries.progress', 'in_progress', 'aired_episodes', 'remaining_episodes', 'next_episode_id', 'segments', 'watched'])
            ->with('mediaItem')
            ->orderByDesc('last_played_at')
            ->get();
        $series = [];
        foreach ($shelf as $entry) {
            $item = $entry->mediaItem;
            if ($this->types->hasIssues($item->type) && $entry->segments !== null) {
                $series[$item->id] = $item;
            }
        }

        $known = $this->issues->many(array_map(fn (MediaItem $item): array => [$item->provider, $item->provider_ref], $series));
        $volume = $only !== null && $index !== [] ? reset($series) : false;
        $previews = $volume === false
            ? $this->preview->many($user, $series, $known, $today)
            : [$volume->id => $this->preview->projected($user, $volume, $index, $today)];
        foreach ($shelf as $key => $entry) {
            $visible = $previews[$entry->media_item_id] ?? null;
            if ($visible === null) {
                if ($entry->watched && $this->types->hasIssues($entry->mediaItem->type)) {
                    $shelf->forget($key);
                }

                continue;
            }
            if ($visible->next === null) {
                $shelf->forget($key);

                continue;
            }
            $entry->next_episode_id = $visible->nextId;
            $entry->in_progress = true;
            $entry->aired_episodes = $visible->available;
            $entry->remaining_episodes = $visible->remaining();
            $entry->progress = $visible->read ?: null;
        }
        $shelf->load('nextPart');

        $rows = array_values($shelf->map(function (LibraryEntry $state) use ($known, $previews): array {
            $item = $state->mediaItem;
            $part = $state->nextPart;
            $card = $part === null ? null : $known[$item->id][$part->provider_ref] ?? null;
            $next = $part === null ? null : MediaItemSummaries::summary(
                $part, posterPath: $part->poster_path ?? $card?->posterPath, releaseDate: $card?->releaseDate($part),
            );
            $pointer = $previews[$item->id]->next ?? null;
            if ($next !== null && $pointer?->issueNumber !== null && $pointer->issueNumber !== $next->issueNumber) {
                $next = $next->withIssueLabel($pointer->issueNumber, $pointer->title);
            }
            if ($next === null && $pointer !== null) {
                // A just-listed issue has no database id until the first write.
                $publication = $known[$item->id][$pointer->ref] ?? null;
                $next = new MediaSummary(
                    type: $pointer->type, ref: $pointer->ref, provider: $item->provider, title: $pointer->title,
                    number: $pointer->number, issueNumber: $pointer->issueNumber, posterPath: $publication?->posterPath,
                    releaseDate: $publication?->releaseDate(), publication: $publication,
                );
            }
            $share = $state->in_progress && $state->aired_episodes > 0 && $state->remaining_episodes !== null
                ? $state->remaining_episodes / $state->aired_episodes
                : $this->totals->remainingShare($item, $state->progress);

            return [
                'entry' => new PlayingEntry(
                    media: $this->cards->withProgress($item),
                    progress: $state->progress,
                    remainingShare: $share,
                    at: $state->last_played_at?->toISOString(),
                    nextPart: $next,
                    preview: $previews[$item->id] ?? null,
                ),
                'order' => new UpNextOrderKeys(
                    remaining: $share === null ? null : [$share],
                    released: $next === null ? $item->release_date?->toDateString() : $next->releaseDate,
                    titleKey: TitleOrder::key($item->titleIn(App::getLocale()), App::getLocale()),
                    activity: $state->last_played_at?->toIso8601String(),
                ),
            ];
        })
            ->all());

        $sort = $user->preferences->upNextSort();
        usort($rows, fn (array $a, array $b): int => $sort->compare($a['order'], $b['order']));

        return array_column($rows, 'entry');
    }
}
