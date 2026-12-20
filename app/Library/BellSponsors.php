<?php

namespace App\Library;

use App\Models\Follow;

/**
 * Who rang a bell for the user, for the line that says so: every followed
 * person, company and collection behind it.
 */
final class BellSponsors
{
    /** In one line; empty for the user's own bell. Reads the three sponsor relations, so load them first. */
    public static function names(Follow $follow): string
    {
        return $follow->viaPeople->pluck('name')
            ->concat($follow->viaCompanies->pluck('name'))
            ->concat($follow->viaLists->map(ListTitles::shown(...)))
            ->implode(', ');
    }
}
