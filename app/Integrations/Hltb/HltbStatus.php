<?php

namespace App\Integrations\Hltb;

/**
 * The status columns of a HowLongToBeat export, each marked with an "X", in
 * the order a mark wins when a row carries several.
 */
enum HltbStatus: string
{
    case Completed = 'completed';
    case Playing = 'playing';
    case Replay = 'replay';
    case Retired = 'retired';
    case Backlog = 'backlog';
}
