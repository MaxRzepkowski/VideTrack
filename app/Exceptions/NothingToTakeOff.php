<?php

namespace App\Exceptions;

/**
 * Taking something off a title nobody stored: it carries no rating, no
 * history, no status and is on no list, and fetching it from its catalog
 * only to find that out would store a title the user never touched.
 */
final class NothingToTakeOff extends LibraryRefusal
{
    public function field(): string
    {
        return 'ref';
    }

    public function reason(): string
    {
        return __('media.this_title_has_nothing_to_take_off');
    }
}
