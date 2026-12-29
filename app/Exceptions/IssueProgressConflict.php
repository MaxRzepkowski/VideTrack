<?php

namespace App\Exceptions;

/** An absolute counter cannot represent an issue history with gaps and rereads. */
final class IssueProgressConflict extends LibraryRefusal
{
    public function field(): string
    {
        return 'progress';
    }

    public function reason(): string
    {
        return __('media.progress_from_issues');
    }
}
