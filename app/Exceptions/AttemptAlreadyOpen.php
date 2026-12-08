<?php

namespace App\Exceptions;

/**
 * A title holds one open attempt at a time: another one opens once the
 * current one is finished or dropped.
 */
final class AttemptAlreadyOpen extends LibraryRefusal
{
    public function field(): string
    {
        return 'status';
    }

    public function reason(): string
    {
        return __('media.an_attempt_is_already_open');
    }
}
