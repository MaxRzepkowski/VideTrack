<?php

namespace App\Exceptions;

/** Another tab may have started or cancelled a cycle while confirmation was open. */
final class WatchCycleChanged extends LibraryRefusal
{
    public function field(): string
    {
        return 'cycle';
    }

    public function reason(): string
    {
        return __('media.history_changed_reload');
    }
}
