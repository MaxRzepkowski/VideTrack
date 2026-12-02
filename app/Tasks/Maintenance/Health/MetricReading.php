<?php

namespace App\Tasks\Maintenance\Health;

/** How a measure reads over a week: a level is compared with the one a week before, a flow is added up over the week. */
enum MetricReading
{
    /** What there is now: the database's size, the titles in the catalogue. */
    case Level;

    /** What happened in one run: rows a clean-up removed. */
    case Flow;
}
