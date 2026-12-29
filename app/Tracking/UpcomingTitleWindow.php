<?php

namespace App\Tracking;

use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Models\MediaItem;

/**
 * Which of a followed creator's titles still count as upcoming. One rule for
 * people, companies and collections alike, so following a director, the
 * studio behind the same film and the saga it continues announce the same
 * moments.
 *
 * A film is not done the day it opens. The day it becomes watchable outside
 * a cinema is a second event worth following, and measured over real
 * titles it lands one to two months after the premiere, rarely past four. Credits carry
 * only the premiere date, so a film that opened recently stays in scope; its
 * home date is known once the title is persisted, and isSpent() then drops
 * the ones already out at home.
 */
final readonly class UpcomingTitleWindow
{
    /** How long after its premiere a film still counts as upcoming; past the usual longest gap. */
    private const HOME_RELEASE_GRACE_DAYS = 180;

    public function __construct(private MediaTypeRegistry $types) {}

    /**
     * A dated title still ahead, or a film that opened within the grace
     * window. A date known only to its year, quarter or month is ahead while
     * any day it may mean is: "2027" stamped on 1 January is still to come
     * in March.
     */
    public function admits(MediaSummary $media): bool
    {
        // A creator's bell follows whole titles. A dated part cannot
        // acquire its own bell or stand in for its parent.
        if ($media->releaseDate === null || ($this->types->has($media->type) && ! $this->types->get($media->type)->isRoot())) {
            return false;
        }

        $graceFloor = today()->subDays(self::HOME_RELEASE_GRACE_DAYS)->toDateString();

        return $this->isAhead($media)
            || ($this->comesHomeLater($media->type) && $media->releasePrecision->isAheadOf($media->releaseDate, $graceFloor));
    }

    /**
     * A title already stored, judged as a credit is: admitted, and not a film
     * already out at home. A part a followed collection gains has its row
     * before anyone asks, so it goes through both steps at once.
     */
    public function admitsStored(MediaItem $item): bool
    {
        $summary = MediaItemSummaries::summary($item);

        return $this->admits($summary) && ! $this->isSpent($summary, $item);
    }

    private function comesHomeLater(string $type): bool
    {
        return $this->types->has($type) && $this->types->get($type)->releasesWhole();
    }

    /**
     * Order before a per-creator cap bites: what is still ahead first
     * (soonest first), then films that just opened, most recent first, since
     * their home release is the furthest away and still worth announcing.
     */
    public function compare(MediaSummary $a, MediaSummary $b): int
    {
        $aAhead = $this->isAhead($a);
        $bAhead = $this->isAhead($b);

        if ($aAhead !== $bAhead) {
            return $aAhead ? -1 : 1;
        }

        return $aAhead
            ? $this->lastDay($a) <=> $this->lastDay($b)
            : $this->lastDay($b) <=> $this->lastDay($a);
    }

    /**
     * A credit admitted only for its home release that, now persisted, has
     * nothing left to count down to. A credit still dated ahead is never
     * second-guessed here. Anything without a home release date (every
     * non-film type, and films without such a date) is judged on its
     * premiere alone.
     */
    public function isSpent(MediaSummary $credit, MediaItem $item): bool
    {
        $today = today();

        return $credit->releaseDate !== null
            && ! $this->isAhead($credit)
            && $item->release_date !== null
            && ! $item->release_date_precision->isAheadOf($item->release_date->toDateString(), $today->toDateString())
            && ($item->home_release_date === null || $item->home_release_date->lte($today));
    }

    private function isAhead(MediaSummary $media): bool
    {
        return $media->releaseDate !== null && $media->releasePrecision->isAheadOf($media->releaseDate, today()->toDateString());
    }

    /** The latest day a title's date may mean; an undated one has none. */
    private function lastDay(MediaSummary $media): string
    {
        return $media->releaseDate === null ? '' : $media->releasePrecision->lastDay($media->releaseDate);
    }
}
