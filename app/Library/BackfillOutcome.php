<?php

namespace App\Library;

/**
 * What became of one fact a backfill brought (a viewing, a rating, a status…):
 * history from elsewhere adds to the library and never overwrites it, so
 * what it does not write it either holds already or is not let in.
 */
enum BackfillOutcome
{
    case Written;
    /** A tied backup entry waits for exact matches to be reserved before it can be counted. */
    case Deferred;
    /** The library holds it already, as given; a counter it lacked (pages, minutes) may have been filled in. */
    case Present;
    /** The library holds a value of its own here (another rating, status or bell), and keeps it. */
    case Differs;
    /** A library rule keeps it out: the title cannot hold it, or the history moved past it. */
    case Refused;
    /** Another record holds the same viewing a little apart ({@see ScrobbleDedup}), so the entry is a duplicate of it. */
    case Duplicate;

    /**
     * A write that tells only whether it changed anything (onto a list, a
     * favorite): unchanged is held already, as far as it says.
     */
    public static function ofChange(bool $changed): self
    {
        return $changed ? self::Written : self::Present;
    }
}
