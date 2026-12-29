<?php

namespace App\Notifications\Events;

use App\Catalog\Data\IssueEntry;
use App\Notifications\Data\EventLine;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use App\Support\Payload;
use App\Tracking\Releases\ReleaseEntry;

/** The calendar and the discovery of an issue already on sale announce the same release. */
final readonly class IssueReleased implements EventKind
{
    public static function of(ReleaseEntry $entry): MediaEventPayload
    {
        $media = $entry->media;
        // A corrected date or printed number does not make another issue.
        $identity = $media->sourceId ?? $media->ref;

        return new MediaEventPayload(
            type: MediaEventType::IssueReleased,
            key: "issue_released:{$media->provider}:{$identity}",
            media: $media->jsonSerialize(),
            showTitle: $entry->showTitle,
            date: $media->releaseDate,
        );
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        return __('notifications.new_issue_of_title', ['title' => $event->showTitle ?? $event->title()], $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        $printed = Payload::string(Payload::map($event->media['extra'] ?? null), 'issueNumber');
        $number = $printed === null ? null : IssueEntry::numberedTitle($printed);
        $title = $event->title();

        return array_values(array_filter([
            $number,
            $title === $number || $title === $event->showTitle || $event->showTitle === null ? null : $title,
        ], fn (?string $fact): bool => $fact !== null && $fact !== ''));
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        return new EventLine(
            subject: $event->showTitle ?? $event->title(),
            label: __('notifications.new_issue', [], $locale),
            facts: $this->detail($event, $locale),
        );
    }
}
