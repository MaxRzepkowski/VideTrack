<?php

namespace App\Exceptions;

/** The archived entry or the chosen destination no longer fits the move. */
final class CannotMoveHistory extends LibraryRefusal
{
    public function field(): string
    {
        return 'target_ref';
    }

    public function reason(): string
    {
        return __('media.cannot_move_history');
    }
}
