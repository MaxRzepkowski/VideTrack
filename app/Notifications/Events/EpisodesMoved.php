<?php

namespace App\Notifications\Events;

use App\Catalog\DatePrecision;
use App\Catalog\MediaItemSummaries;
use App\Models\MediaItem;
use App\Notifications\Copy\CopyFormat;
use App\Notifications\Data\EventLine;
use App\Notifications\Data\ValueChange;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Support\Payload;
use App\Tracking\Data\EpisodeMove;
use InvalidArgumentException;

/**
 * A show's coming episodes moved to other days, or pulled from the schedule:
 * one, told with the day it had and the one it has now, or several as one
 * piece of news listing each with its new day.
 */
final readonly class EpisodesMoved implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    /**
     * Keyed by the show, the week and where each episode went: a schedule
     * reshuffled again the same week is news again, the same move said twice
     * is not.
     *
     * @param  non-empty-list<EpisodeMove>  $moves  with each episode's parent loaded, in season and episode order
     */
    public static function of(MediaItem $show, array $moves): MediaEventPayload
    {
        $cards = array_map(fn (EpisodeMove $move): array => MediaItemSummaries::child(
            $move->episode,
            $move->episode->parent ?? throw new InvalidArgumentException('An episode names its season.'),
        )->jsonSerialize(), $moves);
        $where = implode(',', array_map(fn (EpisodeMove $move): string => "{$move->episode->provider_ref}={$move->newDate()}", $moves));
        $one = count($moves) === 1 ? $moves[0] : null;

        return new MediaEventPayload(
            type: MediaEventType::EpisodesMoved,
            key: "episodes_moved:{$show->type}:{$show->provider_ref}:".today()->format('o-\WW').':'.md5($where),
            media: $cards[0],
            showTitle: $show->titleIn(MediaItemSummaries::locale()),
            date: $one?->newDate(),
            oldDate: $one?->oldDate,
            items: $one === null ? $cards : null,
            // Keyed by its week: nothing to remember once the week is over.
            forgottenWithInbox: true,
        );
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        $show = ['title' => $this->show($event)];

        if ($event->listsSeveral()) {
            return trans_choice('notifications.count_episodes_of_title_changed_dates', count($event->titles()), $show, $locale);
        }

        return $event->date === null
            ? __('notifications.an_episode_of_title_was_pulled', $show, $locale)
            : __('notifications.new_air_date_for_an_episode_of', $show, $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        if ($event->listsSeveral()) {
            return $this->newDays($event, $locale);
        }

        return [$this->format->episodeCode($event->media), ...$this->format->change($this->change($event, $locale))];
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        if ($event->listsSeveral()) {
            return new EventLine(
                subject: $this->show($event),
                label: trans_choice('notifications.count_episodes_changed_dates', count($event->titles()), [], $locale),
                facts: $this->newDays($event, $locale),
            );
        }

        $code = ['code' => $this->format->episodeCode($event->media)];

        return new EventLine(
            subject: $this->show($event),
            label: $event->date === null ? __('notifications.code_pulled', $code, $locale) : __('notifications.code_moved', $code, $locale),
            change: $this->change($event, $locale),
        );
    }

    /** The day it had, struck (a watched episode is known to the day), and the date it has now, or that it has none. */
    private function change(MediaEventPayload $event, string $locale): ?ValueChange
    {
        $was = $this->format->date($event->oldDate, DatePrecision::Day, $locale);

        if ($was === null) {
            return null;
        }

        return new ValueChange(from: $was, to: $this->format->date($event->date, $event->datePrecision(), $locale) ?? __('notifications.no_air_date', [], $locale));
    }

    /**
     * Each episode with the day it airs now, the first few of them.
     *
     * @return list<string>
     */
    private function newDays(MediaEventPayload $event, string $locale): array
    {
        $days = array_map(fn (array $card): string => __('notifications.code_on_date', [
            'code' => $this->format->episodeCode($card),
            'date' => $this->format->date(Payload::string($card, 'releaseDate'), MediaEventPayload::precisionOf($card), $locale) ?? __('notifications.no_air_date', [], $locale),
        ], $locale), $event->items ?? []);

        return $this->format->preview($days, $locale);
    }

    private function show(MediaEventPayload $event): string
    {
        return $event->showTitle ?? $event->title();
    }
}
