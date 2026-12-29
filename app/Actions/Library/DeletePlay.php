<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Library\Events\PlayRemoved;
use App\Library\MutationContext;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Removes one specific viewing from the history — the plays panel unmarks
 * a single attempt, not the whole position. Ownership is settled by the
 * caller; this is the write, and the only place it is announced.
 */
final readonly class DeletePlay
{
    public function __construct(
        private RememberUndoneDrops $remember,
        private Hierarchy $hierarchy,
        private MutationContext $mutations,
    ) {}

    public function execute(User $user, Play $play): void
    {
        DB::transaction(function () use ($user, $play): void {
            // The first individual reading can link issues after route binding.
            $current = $user->plays()->with('mediaItem')->lockForUpdate()->findOrFail($play->id);
            $this->remember->execute($user, [$current]);
            if ($current->issues_mapped) {
                DB::table('undated_issue_reads')->where('user_id', $user->id)->where('play_id', $current->id)->delete();
            }
            $current->delete();

            Event::dispatch(new PlayRemoved(
                userId: $user->id,
                source: $this->mutations->current(),
                itemId: $current->media_item_id,
                rootId: $this->hierarchy->rootOf($current->mediaItem)->id,
                playIds: [$current->id],
            ));
        });
    }
}
