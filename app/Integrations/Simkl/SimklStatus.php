<?php

namespace App\Integrations\Simkl;

/**
 * Where a title stands on a Simkl list. A show being watched, or watched to
 * the end, adds nothing its episodes do not already say; a film has no
 * episodes, so "completed" is its viewing.
 */
enum SimklStatus: string
{
    case Watching = 'watching';
    case Completed = 'completed';
    case OnHold = 'hold';
    case Dropped = 'dropped';
    case PlanToWatch = 'plantowatch';
}
