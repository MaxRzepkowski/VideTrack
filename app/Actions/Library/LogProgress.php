<?php

namespace App\Actions\Library;

use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Exceptions\IssueProgressConflict;
use App\Library\Attempts;
use App\Library\Events\PlayRecorded;
use App\Library\Events\ProgressLogged;
use App\Library\IssueReadings;
use App\Library\LoggedSessions;
use App\Library\MutationContext;
use App\Library\ScrobbleDedup;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Session progress on flat progress types (games). A session (`add`)
 * accumulates minutes and always flips the status to in-progress — logging
 * playtime IS playing, even on an on-hold title, and on a dropped one it
 * carries the dropped attempt on ({@see UndoDrop}); only starting over
 * ({@see StartOver}) opens a new one. An absolute edit
 * (`set`, the pencil editor) only corrects the counter and leaves the status
 * alone. Completing the title later moves the counter into the play's
 * `amount` (MarkWatched) and clears this row.
 *
 * On positional types with a real maximum (books/manga/comics), reaching the
 * last page/chapter/issue IS finishing the title: the counter is frozen into a
 * completed play and this row cleared, so a title parked at its maximum lands
 * in the completed history instead of staying "in progress" forever. Flat
 * types (games: minutes) have no maximum and never auto-complete. A title
 * already finished, with nothing open, is not finished again by its last
 * page: a reader repeating where it stands, or a client sending it twice,
 * reports no new reading. A reread starts below the last page.
 */
final readonly class LogProgress
{
    public function __construct(
        private IssueReadings $issues,
        private MediaTypeRegistry $types,
        private MarkWatched $markWatched,
        private UndoDrop $undoDrop,
        private MutationContext $mutations,
        private ProgressTotals $totals,
        private Attempts $attempts,
        private ScrobbleDedup $dedup,
    ) {}

    /**
     * @param  CarbonImmutable|null  $occurredAt  the device's report time, absent for a manual change
     * @return bool false when an existing completion already covers this report
     */
    public function execute(User $user, MediaItem $item, ?int $add, ?int $set, ?CarbonImmutable $occurredAt = null): bool
    {
        // Positional types (books/manga/comics) carry a real maximum
        // (pages/chapters/issues); the counter is clamped to it so a stray
        // `set=99999` can't overshoot and later inflate the frozen play amount.
        // Games (minutes) have no cap, so nothing clamps them.
        $cap = $this->totals->of($item);
        $series = $this->types->hasIssues($item->type);

        // Read-modify-write is serialized in a transaction so concurrent
        // sessions don't lose an increment, and a racing first insert can't
        // trip the unique(user_id, media_item_id) constraint.
        return DB::transaction(function () use ($user, $item, $add, $set, $cap, $occurredAt, $series): bool {
            if ($this->issues->hasIndividualHistory($user, $item)) {
                throw new IssueProgressConflict('The volume already tracks individual issues.');
            }

            // A second device can repeat the last page after a new attempt
            // has already started. Do not reopen a drop for such a duplicate.
            if ($occurredAt !== null && $cap !== null && $set !== null && $set >= $cap && $this->dedup->alreadyPlayed($user, $item, $occurredAt)) {
                return false;
            }

            // A session on a dropped title carries the dropped attempt on: it
            // resumes at the counter the drop froze, and this one adds to it.
            $this->undoDrop->execute($user, $item, LoggedSessions::KeepCounter);

            $state = MediaUserState::query()
                ->where('user_id', $user->id)
                ->where('media_item_id', $item->id)
                ->lockForUpdate()
                ->first()
                ?? new MediaUserState([
                    'user_id' => $user->id,
                    'media_item_id' => $item->id,
                ]);

            if ($add !== null) {
                $state->progress = $this->clamp(($state->progress ?? 0) + $add, $cap);
                $state->status = MediaUserStatus::InProgress;
            }

            if ($set !== null) {
                $state->progress = $this->clamp($set, $cap);
                $state->status ??= MediaUserStatus::InProgress;
            }

            // A last page and a separate completion can arrive from two
            // readers. Both describe the same moment, even when sent offline.
            if ($cap !== null && $state->progress >= $cap) {
                if ($this->attempts->closedByCompletion($user, $item)) {
                    return false;
                }

                // A legacy device reports one volume completion. It has no
                // individual dates, so preserve it exactly as on upgrade.
                if ($series) {
                    $play = Play::query()->create([
                        'user_id' => $user->id,
                        'media_item_id' => $item->id,
                        'amount' => $cap,
                        'source' => $this->mutations->current()->value(),
                        'outcome' => PlayOutcome::Completed,
                        'watched_at' => $occurredAt ?? now(),
                    ]);
                    $state->delete();
                    Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $item, $item, [$play]));

                    return true;
                }

                // MarkWatched announces completion, so one intent sends one event.
                $this->markWatched->execute($user, $item, $occurredAt === null ? WatchedAt::now() : WatchedAt::at($occurredAt), $cap);

                return true;
            }

            if ($occurredAt !== null) {
                // A later position from the same offline session can still
                // predate delivery. Even a drop just reopened belongs to it.
                if ($state->created_at === null || $state->created_at->isAfter($occurredAt)) {
                    $state->setCreatedAt($occurredAt);
                }
                $state->setUpdatedAt($occurredAt);
                $state->timestamps = false;
            }
            $state->save();

            Event::dispatch(new ProgressLogged(
                userId: $user->id,
                source: $this->mutations->current(),
                itemId: $item->id,
                added: $add,
                set: $set,
                progress: $state->progress ?? 0,
            ));

            return true;
        });
    }

    private function clamp(int $value, ?int $cap): int
    {
        $value = max(0, $value);

        return $cap === null ? $value : min($value, $cap);
    }
}
