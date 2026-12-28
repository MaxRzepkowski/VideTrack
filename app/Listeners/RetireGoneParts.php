<?php

namespace App\Listeners;

use App\Actions\Media\RemoveOrphanTitles;
use App\Events\Media\EpisodeCopiesFound;
use App\Events\Media\PartsVanished;
use App\Library\LibraryHolders;
use App\Library\OrphanCheck;

/**
 * Seasons and episodes a refresh found gone from the provider — deleted, or
 * merged into another. A part nobody holds anything on goes, so a shortened
 * season stops counting an episode that will never air as one still to
 * watch. A part somebody watched, rated or listed stays: their history is
 * worth more than a tidy tree.
 */
final readonly class RetireGoneParts
{
    public function __construct(private RemoveOrphanTitles $remove, private LibraryHolders $holders) {}

    public function handle(PartsVanished|EpisodeCopiesFound $event): void
    {
        if ($event instanceof EpisodeCopiesFound) {
            // Only make room for an original somebody still holds. Even
            // one favorite on the replacement keeps both rows separate.
            $empty = $this->holders->unreferencedOf(array_keys($event->copies));
            $copies = array_diff_key($event->copies, array_flip($empty));
            $this->remove->execute(array_values($copies));

            return;
        }

        $this->remove->execute($event->partIds, OrphanCheck::ProviderRemoval);

        // Check each level separately: keeping a season must not pin every
        // archived episode that used to belong to it.
        foreach ($event->previouslyGone as $ids) {
            $this->remove->execute($ids, OrphanCheck::ProviderRemoval);
        }
    }
}
