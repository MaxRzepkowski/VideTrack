<?php

namespace App\Integrations\Yamtrack;

/** Where a title stands in Yamtrack, as its export writes it. */
enum YamtrackStatus: string
{
    case Completed = 'Completed';
    case InProgress = 'In progress';
    case Planning = 'Planning';
    case Paused = 'Paused';
    case Dropped = 'Dropped';
}
