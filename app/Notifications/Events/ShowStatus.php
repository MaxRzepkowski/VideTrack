<?php

namespace App\Notifications\Events;

use App\Catalog\MediaItemSummaries;
use App\Catalog\TitleStatus;
use App\Models\MediaItem;
use App\Notifications\Copy\CopyFormat;
use App\Notifications\Data\EventLine;
use App\Notifications\Data\ValueChange;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;

/** A show's status changed: renewed, ended, cancelled. */
final readonly class ShowStatus implements EventKind
{
    public function __construct(private CopyFormat $format) {}

    public static function of(MediaItem $root, string $status, string $oldStatus): MediaEventPayload
    {
        return new MediaEventPayload(
            type: MediaEventType::ShowStatus,
            key: self::keyOf($root, $status),
            media: MediaItemSummaries::summary($root)->jsonSerialize(),
            status: $status,
            oldStatus: $oldStatus,
            // Ended, back, ended again: each change is news.
            topic: self::topicOf($root),
        );
    }

    /** The subject a show's status is remembered under. */
    public static function topicOf(MediaItem $root): string
    {
        return "show_status:{$root->type}:{$root->provider_ref}";
    }

    /** The key of a show standing at a status. */
    public static function keyOf(MediaItem $root, string $status): string
    {
        return self::topicOf($root).':'.str($status)->slug()->value();
    }

    public function title(MediaEventPayload $event, string $locale): string
    {
        return __('notifications.title_changed_status', ['title' => $event->title()], $locale);
    }

    public function detail(MediaEventPayload $event, string $locale): array
    {
        return $this->format->change($this->change($event, $locale));
    }

    public function line(MediaEventPayload $event, string $locale): EventLine
    {
        return new EventLine(subject: $event->title(), label: __('notifications.status_change', [], $locale), change: $this->change($event, $locale));
    }

    /** The status it moved to, from the one before when there was one. */
    private function change(MediaEventPayload $event, string $locale): ?ValueChange
    {
        $status = self::statusOf($event->status);

        return $status === null ? null : new ValueChange(from: self::statusOf($event->oldStatus)?->label($locale), to: $status->label($locale));
    }

    /** A stored status; null when there was none, or it is one this version does not know. */
    private static function statusOf(?string $status): ?TitleStatus
    {
        return $status === null ? null : TitleStatus::tryFrom($status);
    }
}
