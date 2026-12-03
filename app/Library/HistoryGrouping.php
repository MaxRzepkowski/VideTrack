<?php

namespace App\Library;

/**
 * What one row of a history listing stands for: the position a play was
 * logged on (an episode), or the title above it (its show), for a client
 * asking what was watched rather than every episode of it.
 */
enum HistoryGrouping: string
{
    case Position = 'position';
    case Title = 'title';
}
