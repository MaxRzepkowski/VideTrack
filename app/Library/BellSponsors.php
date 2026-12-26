<?php

namespace App\Library;

use App\Models\Company;
use App\Models\Follow;
use App\Models\Person;

/**
 * Who rang a bell for the user, for the line that says so: every followed
 * person, company and collection behind it.
 */
final class BellSponsors
{
    /**
     * None for the user's own bell. Reads the three sponsor relations, so load them first.
     *
     * @return list<string>
     */
    public static function names(Follow $follow): array
    {
        return [
            ...$follow->viaPeople->map(fn (Person $person): string => $person->name),
            ...$follow->viaCompanies->map(fn (Company $company): string => $company->name),
            ...$follow->viaLists->map(ListTitles::shown(...)),
        ];
    }

    /** The names in one line; empty for the user's own bell. */
    public static function line(Follow $follow): string
    {
        return implode(', ', self::names($follow));
    }
}
