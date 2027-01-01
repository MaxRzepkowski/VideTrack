<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Exceptions\NoReleaseDate;
use App\Models\MediaItem;
use App\Models\User;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;

/**
 * When a play or a drop happened, as the user or the source said it: at a
 * moment, on the item's own release date, or at a time nobody remembers. A cascade over a show stamps
 * every episode with its own release date, so the date is read per item.
 */
final readonly class WatchedAt
{
    private function __construct(
        private ?CarbonImmutable $moment,
        /** Without a moment: whether an item never released falls back to now instead of being refused. */
        private bool $releaseOrNow = false,
        private bool $unknown = false,
    ) {}

    public static function at(CarbonImmutable $moment): self
    {
        return new self($moment);
    }

    public static function now(): self
    {
        return new self(CarbonImmutable::now());
    }

    /** "On its release date", asked for explicitly: an item without one cannot be stamped so. */
    public static function releaseDate(): self
    {
        return new self(null);
    }

    /** The release date where there is one, else now: a drop "on release". */
    public static function releaseDateOrNow(): self
    {
        return new self(null, releaseOrNow: true);
    }

    /** It happened, but when is not known: the entry is kept without a date. */
    public static function unknown(): self
    {
        return new self(null, unknown: true);
    }

    /** @return CarbonImmutable|null null when the date is not known */
    public function of(MediaItem $item, User $user): ?CarbonImmutable
    {
        if ($this->moment !== null || $this->unknown) {
            return $this->moment;
        }

        $calendar = UserCalendar::of($user);
        $today = $calendar->today();
        // An airing slot can fall on a different day on the viewer's clock.
        $day = $item->release_time?->toImmutable()->setTimezone($today->getTimezone())->toDateString()
            ?? $item->release_date?->toDateString();
        if ($day !== null && $item->hasAired($today)) {
            return StoredTime::of($calendar->startOf($day));
        }

        return $this->releaseOrNow ? CarbonImmutable::now() : throw new NoReleaseDate("Item [{$item->id}] has no release date to stamp.");
    }
}
