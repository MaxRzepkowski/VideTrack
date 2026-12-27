<?php

namespace App\Suggestions\Data;

use App\Catalog\Data\MediaSummary;
use App\Catalog\DatePrecision;
use App\Models\MediaItem;
use Carbon\CarbonInterface;

/**
 * Where a user stands with a batch of titles: which they finished, and which
 * they have settled some other way (started, dropped).
 */
final readonly class TitleStandings
{
    /**
     * @param  array<string, true>  $finished  by {@see MediaSummary::key()}
     * @param  array<string, true>  $touched  started or dropped, not finished
     * @param  array<string, array{0: string|null, 1: DatePrecision}>  $storedDates  each stored title's release date and how much of it is known, by key
     */
    public function __construct(
        private array $finished,
        private array $touched,
        private CarbonInterface $today,
        private array $storedDates,
    ) {}

    public function hasFinished(MediaSummary $title): bool
    {
        return isset($this->finished[$title->key()]);
    }

    /** Out already and nothing the user has begun, finished or dropped. */
    private function isOpen(MediaSummary $title): bool
    {
        return $this->isOut($title) && ! isset($this->finished[$title->key()]) && ! isset($this->touched[$title->key()]);
    }

    /**
     * Open, and fit to put forward on a shelf: a shelf is curated, so a title
     * without a poster is not, whichever shelf it would stand on.
     */
    public function isSuggestible(MediaSummary $title): bool
    {
        return $this->isOpen($title) && $title->posterPath !== null;
    }

    /**
     * Out by the freshest date known, the stored title's, else the card's.
     * A date known only to its year, quarter or month is out once every day
     * it may mean has passed: "2026" is still to come in October 2026.
     */
    public function isOut(MediaSummary $title): bool
    {
        [$date, $precision] = $this->storedDates[$title->key()] ?? [$title->releaseDate, $title->releasePrecision];

        return $date !== null && MediaItem::airedBy($precision->lastDay($date), null, $this->today);
    }
}
