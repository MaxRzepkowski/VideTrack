<?php

namespace App\Notifications\Events;

use App\Catalog\DatePrecision;
use App\Notifications\Copy\CopyFormat;
use App\Notifications\Data\EventLine;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Support\Payload;
use App\Tracking\Releases\ReleaseEntry;

/** A title out today: a film's premiere, a game's or a book's, a game's DLC. */
final readonly class Premiere implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    public static function of(ReleaseEntry $entry, string $today): MediaEventPayload
    {
        return Released::entry(MediaEventType::Premiere, $entry, $today);
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        $date = $this->releaseDate($event, $locale)['date'];

        return $date === null
            ? __('notifications.out_today_title', ['title' => $event->title()], $locale)
            : __('notifications.release_on_title', ['title' => $event->title(), 'date' => $date], $locale);
    }

    /** Where it comes out, when the release names its platforms. */
    public function detail(MediaEventPayload $event, string $locale): array
    {
        $platform = Payload::string(Payload::map($event->media['extra'] ?? null), 'platform');

        return [...$this->format->relatedFacts($event, $locale), ...($platform === null ? [] : [$platform])];
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        ['date' => $date, 'past' => $past] = $this->releaseDate($event, $locale);

        $label = $date === null ? __('notifications.out_today', [], $locale) : __('notifications.release_on', ['date' => $date], $locale);

        return new EventLine(
            subject: $event->title(),
            label: $label,
            facts: $this->detail($event, $locale),
            inboxLabel: $past ? __('notifications.out_now', [], $locale) : $label,
        );
    }

    /**
     * The inbox links to the release details. A delayed digest needs the date in its own text.
     *
     * @return array{date: string|null, past: bool}
     */
    private function releaseDate(MediaEventPayload $event, string $locale): array
    {
        $day = Payload::calendarDay($event->date)?->toDateString();
        $today = $event->readerDay ?? today()->toDateString();

        return [
            'date' => $day === $today ? null : $this->format->date($day, DatePrecision::Day, $locale),
            'past' => $day !== null && $day < $today,
        ];
    }
}
