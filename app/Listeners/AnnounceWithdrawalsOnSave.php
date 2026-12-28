<?php

namespace App\Listeners;

use App\Actions\Media\AnnounceArchivedEpisodes;
use App\Events\Media\TitlePersisted;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Saving a new episode can also retire an old one. A refresh handles
 * the same news itself so it can count the notifications in its report.
 */
final readonly class AnnounceWithdrawalsOnSave implements ShouldHandleEventsAfterCommit
{
    public function __construct(private AnnounceArchivedEpisodes $announce) {}

    public function handle(TitlePersisted $event): void
    {
        $this->announce->execute($event->withdrawn);
    }
}
