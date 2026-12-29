<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Exceptions\IssueProgressConflict;
use App\Library\Events\PlayAmountChanged;
use App\Library\IssueReadings;
use App\Library\MutationContext;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Corrects the recorded cost of one closed attempt (games: hours of that
 * playthrough) — e.g. post-game content played after completing.
 */
final readonly class UpdatePlayAmount
{
    public function __construct(
        private IssueReadings $issues,
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private MutationContext $mutations,
    ) {}

    public function execute(User $user, Play $play, ?int $amount): void
    {
        DB::transaction(function () use ($user, $play, $amount): void {
            $current = $user->plays()->with('mediaItem')->lockForUpdate()->findOrFail($play->id);
            $previous = $current->amount;
            if ($previous === $amount) {
                return;
            }

            $item = $current->mediaItem;
            if ($current->issues_mapped || $this->types->isIssue($item->type)
                || ($this->types->hasIssues($item->type) && ($previous === null || $this->issues->hasIndividualHistory($user, $item)))) {
                throw new IssueProgressConflict('The reading is tracked by issue.');
            }

            $current->update(['amount' => $amount]);

            Event::dispatch(new PlayAmountChanged(
                userId: $user->id,
                source: $this->mutations->current(),
                itemId: $current->media_item_id,
                rootId: $this->hierarchy->rootOf($item)->id,
                playId: $current->id,
                amount: $amount,
                previous: $previous,
            ));
        });
    }
}
