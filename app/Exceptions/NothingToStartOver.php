<?php

namespace App\Exceptions;

/**
 * Only a show watched to its end, or dropped after an episode, starts a new
 * cycle: one half way through carries on, and one dropped untouched is
 * resumed, which is the same thing.
 */
final class NothingToStartOver extends LibraryRefusal
{
    public function field(): string
    {
        return 'status';
    }

    public function reason(): string
    {
        return __('media.only_a_show_watched_to_its_end');
    }
}
