<?php

namespace App\Notifications\Events;

use App\Catalog\EpisodeBadge;
use App\Notifications\Copy\CopyFormat;
use App\Notifications\Data\EventLine;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Support\Payload;
use App\Tracking\Releases\ReleaseEntry;
use InvalidArgumentException;

/** A show's episodes out today: one, or several as one piece of news, and the one opening a season premieres it. */
final readonly class EpisodesReleased implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    /** One episode out today. */
    public static function one(ReleaseEntry $entry, string $today): MediaEventPayload
    {
        return Released::entry($entry->opensSeason() ? MediaEventType::SeasonPremiere : MediaEventType::EpisodeAired, $entry, $today);
    }

    /**
     * Several episodes of one show out today, as one event that lists them: a
     * season dropped at once is one piece of news. It premieres the season
     * when one of them opens it, and leads with that one. Keyed by the show,
     * the day and the episodes, so a catch-up re-run says nothing new; each
     * episode is settled as said under the key it would have alone, and its
     * producer leaves those out, so the ones dated today after the day's run
     * arrive in a notification of their own.
     *
     * @param  list<ReleaseEntry>  $episodes  of one show, in season and episode order
     */
    public static function several(array $episodes, string $today): MediaEventPayload
    {
        if (count($episodes) < 2) {
            throw new InvalidArgumentException('One episode is one(); this lists several.');
        }

        $opener = array_find($episodes, fn (ReleaseEntry $entry): bool => $entry->opensSeason());
        $lead = $opener ?? $episodes[0];
        $said = array_map(fn (ReleaseEntry $entry): string => Released::key($entry, $today), $episodes);

        return new MediaEventPayload(
            type: $opener === null ? MediaEventType::EpisodeAired : MediaEventType::SeasonPremiere,
            key: "episodes_released:{$lead->rootId}:{$today}:".md5(implode(',', array_map(fn (ReleaseEntry $entry): string => $entry->media->ref, $episodes))),
            media: $lead->media->jsonSerialize(),
            showTitle: $lead->showTitle,
            date: $today,
            season: $lead->media->seasonNumber,
            items: array_map(fn (ReleaseEntry $entry): array => $entry->media->jsonSerialize(), $episodes),
            settles: array_combine($said, $said),
            // Keyed by its day: nothing to remember once the day is over.
            forgottenWithInbox: true,
        );
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        $show = ['title' => $event->showTitle ?? $event->title()];

        return match ($this->headline($event)) {
            EpisodeBadge::SeriesPremiere => __('notifications.series_premiere_of_title', $show, $locale),
            EpisodeBadge::SeasonPremiere => __('notifications.season_premiere_of_title', $show, $locale),
            EpisodeBadge::SeasonFinale => __('notifications.season_finale_of_title', $show, $locale),
            EpisodeBadge::SeriesFinale => __('notifications.series_finale_of_title', $show, $locale),
            default => $event->listsSeveral()
                ? trans_choice('notifications.count_new_episodes_of_title', count($event->titles()), $show, $locale)
                : __('notifications.new_episode_of_title', $show, $locale),
        };
    }

    /**
     * An episode's code and title, and the season's first half it closes. A
     * show's episodes out together say only what the headline does not: how
     * many a season opened with, else the finale among them.
     */
    public function detail(MediaEventPayload $event, string $locale): array
    {
        if ($event->listsSeveral()) {
            if ($event->type === MediaEventType::SeasonPremiere) {
                return [trans_choice('common.count_episode', count($event->titles()), [], $locale)];
            }

            $badges = array_map($this->badge(...), $event->items ?? []);
            $finale = array_find($badges, fn (?EpisodeBadge $badge): bool => $badge?->isFinale() === true);

            return $finale === null ? [] : [$finale->label($locale)];
        }

        $break = $this->badge($event->media) === EpisodeBadge::MidSeasonFinale ? EpisodeBadge::MidSeasonFinale->label($locale) : '';

        return array_values(array_filter(
            [$this->format->episodeCode($event->media, $event->season), $event->title(), $break],
            fn (string $fact): bool => $fact !== '',
        ));
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        return new EventLine(
            subject: $event->showTitle ?? $event->title(),
            label: $this->headline($event)?->label($locale) ?? ($event->listsSeveral()
                ? trans_choice('notifications.count_new_episodes', count($event->titles()), [], $locale)
                : __('notifications.new_episode', [], $locale)),
            facts: $this->detail($event, $locale),
            atAirTime: true,
        );
    }

    /**
     * What the news leads with besides an episode being out: the premiere it
     * opens with, or the finale a single episode is. A break half-way through
     * a season closes nothing, and several episodes lead with their number:
     * both are named in the details. An event stored without its episode's
     * badge premieres the season its kind says.
     */
    private function headline(MediaEventPayload $event): ?EpisodeBadge
    {
        $badge = $this->badge($event->media);

        if ($event->type === MediaEventType::SeasonPremiere) {
            return $badge === EpisodeBadge::SeriesPremiere ? $badge : EpisodeBadge::SeasonPremiere;
        }

        return ! $event->listsSeveral() && $badge?->isFinale() === true && $badge !== EpisodeBadge::MidSeasonFinale ? $badge : null;
    }

    /**
     * @param  array<array-key, mixed>  $episode  its card, as stored
     */
    private function badge(array $episode): ?EpisodeBadge
    {
        return Payload::enum(Payload::map($episode['extra'] ?? null), 'episodeBadge', EpisodeBadge::class);
    }
}
