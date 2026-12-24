<?php

namespace App\Library;

/** What kind of way in a state mutation came through ({@see MutationSource}). There is deliberately no sync: VideTrack never synchronizes with another service. */
enum MutationKind: string
{
    case Ui = 'ui';
    case Api = 'api';
    case Import = 'import';
    case Scrobble = 'scrobble';
}
