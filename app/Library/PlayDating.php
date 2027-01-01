<?php

namespace App\Library;

use Carbon\CarbonImmutable;

/**
 * What the date of a viewing from elsewhere is, and so what tells one such
 * viewing from another when the same history arrives again.
 */
enum PlayDating
{
    /** When the viewing happened: two entries a moment apart are two viewings. */
    case Viewing;

    /**
     * When the source last saw activity on the title (a launcher's "last
     * played", a tracker's "updated"). It moves between two exports of the
     * same history, so it tells neither one viewing from another nor the
     * cycle it was in: it stands for any viewing of the item already held.
     */
    case Activity;

    /**
     * When the source was told of it: a film ticked off on a list, an entry
     * last edited. It happened by then, but when nobody said, so the entry is
     * kept without a date. Like an activity it stands for any viewing already
     * held, and it weighs the entry against what the library learned since.
     */
    case Listed;

    /** The date the entry is kept under. */
    public function kept(?CarbonImmutable $at): ?CarbonImmutable
    {
        return $this === self::Listed ? null : $at;
    }
}
