<?php

namespace App\Actions\Library;

use App\Accounts\UserCalendar;
use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Exceptions\IssueProgressConflict;
use App\Library\Attempts;
use App\Library\Data\PlayCorrection;
use App\Library\Events\PlayAmountChanged;
use App\Library\Events\PlayRedated;
use App\Library\IssueReadings;
use App\Library\MutationContext;
use App\Library\WatchedAt;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Corrects one closed attempt in place: what it cost (games: post-game
 * content played after completing) and when it was. It stays the same entry,
 * in the cycle it was logged in, whatever its new date.
 */
final readonly class UpdatePlay
{
    public function __construct(
        private IssueReadings $issues,
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private MutationContext $mutations,
    ) {}

    public function execute(User $user, Play $play, PlayCorrection $correction): void
    {
        DB::transaction(function () use ($user, $play, $correction): void {
            $current = $user->plays()->with('mediaItem')->lockForUpdate()->findOrFail($play->id);

            if ($correction->correctsAmount) {
                $this->correctAmount($user, $current, $correction->amount);
            }

            if ($correction->watchedAt !== null) {
                $this->redate($user, $current, $correction->watchedAt);
            }
        });
    }

    private function correctAmount(User $user, Play $play, ?int $amount): void
    {
        $previous = $play->amount;
        if ($previous === $amount) {
            return;
        }

        $item = $play->mediaItem;
        if ($play->issues_mapped || $this->types->isIssue($item->type)
            || ($this->types->hasIssues($item->type) && ($previous === null || $this->issues->hasIndividualHistory($user, $item)))) {
            throw new IssueProgressConflict('The reading is tracked by issue.');
        }

        $play->update(['amount' => $amount]);

        Event::dispatch(new PlayAmountChanged(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $play->media_item_id,
            rootId: $this->hierarchy->rootOf($item)->id,
            playId: $play->id,
            amount: $amount,
            previous: $previous,
        ));
    }

    private function redate(User $user, Play $play, WatchedAt $watchedAt): void
    {
        $calendar = UserCalendar::of($user);
        $at = $watchedAt->of($play->mediaItem, $user);
        $shown = $play->date_precision->shown($play->watched_at, $calendar);

        // A request keeps its times to the minute: the entry's own moment handed back is no correction.
        if ($at === null ? $shown === null : $shown?->startOfMinute()->equalTo($at->startOfMinute()) === true) {
            return;
        }

        $previous = $play->watched_at?->toImmutable();
        Attempts::rememberDate($play);
        $play->update(Attempts::redated($play, $at, $calendar));

        Event::dispatch(new PlayRedated(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $play->media_item_id,
            rootId: $this->hierarchy->rootOf($play->mediaItem)->id,
            playId: $play->id,
            watchedAt: $at,
            previous: $previous,
        ));
    }
}
