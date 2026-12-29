<?php

namespace App\Library;

/** What an import can still do with an undated issue absent from the reader's history. */
enum IssueReadReferenceState: string
{
    case Pending = 'pending';
    case Removed = 'removed';
}
