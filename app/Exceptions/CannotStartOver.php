<?php

namespace App\Exceptions;

/**
 * Starting over opens a new attempt beside the history: a title with nothing
 * in its history has nothing to start over beside, and its first attempt is
 * simply written to it.
 */
final class CannotStartOver extends LibraryRefusal
{
    public function field(): string
    {
        return 'status';
    }

    public function reason(): string
    {
        return __('media.only_a_title_with_a_history_can');
    }
}
