<?php

namespace App\Library;

/** What one report says a playback came to. */
enum PlaybackState
{
    /** It was playing then: a start, a pause, a position on the way. */
    case Playing;

    /** It counts as watched. */
    case Finished;

    /** It stopped short of watched. */
    case StoppedShort;
}
