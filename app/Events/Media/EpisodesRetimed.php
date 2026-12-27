<?php

namespace App\Events\Media;

/**
 * Broadcast slots of a stored show's episodes came in, moved or went: an
 * episode may be out on another day than its date alone said. Not a user's
 * act; whatever is worked out from the slots is worked out again from here.
 */
final readonly class EpisodesRetimed
{
    public function __construct(
        /** The show, a hierarchy root. */
        public int $itemId,
    ) {}
}
