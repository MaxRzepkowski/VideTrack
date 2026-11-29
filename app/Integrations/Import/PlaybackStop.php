<?php

namespace App\Integrations\Import;

/** What the place a playback stopped at is, for one short of watched. */
enum PlaybackStop
{
    /** Where it ended, as a log keeps it: one short of watched is said in the report. */
    case Final;

    /** Where it stands so far, as a player saves it: one short of watched may still go on, and says nothing. */
    case Latest;
}
