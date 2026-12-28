<?php

namespace App\Tracking\Releases;

use App\Accounts\Preferences\NotificationEvent;
use App\Accounts\Preferences\PreferenceKeys;
use App\Accounts\UserCalendar;
use App\Catalog\ItemMetadata;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeDefinition;
use App\Enums\PlayOutcome;
use App\Library\WatchCycleResolver;
use App\Models\MediaItem;
use App\Models\Play;
use App\Tracking\Settings\TypeOption;
use App\Tracking\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use LogicException;

/**
 * A series' releases are its episodes airing in the window — specials
 * included: a special airing is still a release worth surfacing. Episodes of
 * a SKIPPED season (a dropped play on the season node in the show's current
 * cycle) stay out: the user deliberately settled that season this time round,
 * and a rewatch brings it back.
 */
final readonly class EpisodeReleases implements ReleaseSource
{
    /**
     * Every tracked series shows its episodes in the views; whether one airing
     * pings is the series' own question.
     */
    public function typeOptions(MediaTypeDefinition $type): array
    {
        return [TypeOption::on(
            key: 'episodes',
            label: 'settings.new_episodes',
            description: 'settings.an_episode_of_a_tracked_show',
            phrase: 'settings.phrase_new_episodes',
            surfaces: [Surface::Notifications],
            preference: fn (): string => PreferenceKeys::notifies(NotificationEvent::Episodes),
        )];
    }

    public function releases(array $rootIds, ReleaseWindow $window): Collection
    {
        $episodes = MediaItem::query()
            ->whereNull('gone_at')
            ->whereIn('parent_id', MediaItem::query()->select('id')->whereIn('parent_id', $rootIds)->whereNull('gone_at'))
            ->whereNotIn('parent_id', Play::query()
                ->select('plays.media_item_id')
                ->join('media_items as skipped_seasons', 'skipped_seasons.id', '=', 'plays.media_item_id')
                ->where('plays.user_id', $window->viewer->id)
                ->where('plays.outcome', PlayOutcome::Dropped->value)
                ->whereRaw('coalesce(plays.watch_cycle_id, 0) = '.WatchCycleResolver::activeCycleSql('plays.user_id', 'skipped_seasons.parent_id')))
            // A day wider on each side: an episode with a broadcast slot stands
            // on the viewer's day of it, up to a day off its air date.
            ->datedWithin('release_date', $this->dayBefore($window->from), $this->dayAfter($window->to))
            ->orderBy('number')
            ->orderBy('id')
            ->get();

        if ($episodes->isEmpty()) {
            return new Collection;
        }

        $calendar = UserCalendar::of($window->viewer);
        $seasons = MediaItem::query()
            ->whereIn('id', $episodes->pluck('parent_id')->unique()->values())
            ->get(['id', 'parent_id', 'number'])
            ->keyBy('id');
        $shows = MediaItem::query()
            ->whereIn('id', $seasons->pluck('parent_id')->unique()->values())
            ->get()
            ->keyBy('id');

        return $episodes
            ->toBase()
            ->map(function (MediaItem $episode) use ($shows, $seasons, $window): ReleaseEntry {
                $season = $seasons->get($episode->parent_id) ?? throw new LogicException('The seasons were read by these episodes\' parents.');
                $show = $shows->get($season->parent_id) ?? throw new LogicException('The shows were read by these seasons\' parents.');
                $showTitle = $show->titleIn(App::getLocale());
                $metadata = ItemMetadata::fromStored($episode->metadata);

                return new ReleaseEntry(
                    media: MediaItemSummaries::summary($episode, [
                        'showTitle' => $showTitle,
                        // Fallback thumbnail when the episode has no still.
                        'showBackdrop' => $show->backdrop_path,
                        // Portrait art for the dashboard's day panel: an
                        // episode never has one of its own.
                        'showPoster' => $show->posterIn(App::getLocale()),
                        ...$window->followedViaOf($show),
                    ], seasonNumber: $season->number, episodeType: $metadata->episodeType, episodeBadge: $metadata->episodeBadge),
                    rootId: $show->id,
                    rootType: $show->type,
                    showTitle: $showTitle,
                    itemId: $episode->id,
                );
            })
            ->filter(fn (ReleaseEntry $entry): bool => ($day = $entry->dayFor($calendar)) !== null && $window->contains($day))
            ->values();
    }

    private function dayBefore(string $day): string
    {
        return CarbonImmutable::parse($day)->subDay()->toDateString();
    }

    private function dayAfter(string $day): string
    {
        return CarbonImmutable::parse($day)->addDay()->toDateString();
    }
}
