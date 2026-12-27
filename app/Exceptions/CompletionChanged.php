<?php

namespace App\Exceptions;

/** A status change can only replace the completion the viewer saw. */
final class CompletionChanged extends LibraryRefusal
{
    public function field(): string
    {
        return 'play_id';
    }

    public function reason(): string
    {
        return __('media.history_changed_reload');
    }
}
