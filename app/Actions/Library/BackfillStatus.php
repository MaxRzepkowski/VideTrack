<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\MediaUserStatus;
use App\Library\Attempts;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\BackfillRules;
use App\Library\Events\MediaStatusChanged;
use App\Library\Events\ProgressLogged;
use App\Library\IssueReadings;
use App\Library\MutationContext;
use App\Library\RecordKind;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

/**
 * An open attempt (on hold, in progress) from the user's history elsewhere,
 * on a position whose type holds one. An open attempt the user has here
 * stands; a viewing or a drop dated after it means it closed since, so it is
 * not added ({@see BackfillRules::completedAfter()}, {@see BackfillRules::droppedAfter()}).
 * One without a date cannot say it is newer than an attempt closed here, so
 * it opens only a position whose latest attempt is not closed. A counter the
 * first import lacked fills in when both agree on the status.
 */
final readonly class BackfillStatus
{
    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private BackfillRules $rules,
        private Attempts $attempts,
        private MutationContext $mutations,
        private IssueReadings $issues,
    ) {}

    /**
     * @param  int|null  $progress  the open attempt's counter (pages, chapters, minutes)
     */
    public function execute(
        User $user,
        MediaItem $item,
        MediaUserStatus $status,
        BackfillBatch $batch,
        ?CarbonImmutable $setAt = null,
        ?int $progress = null,
        ?CarbonImmutable $updatedAt = null,
        RecordKind $record = RecordKind::History,
    ): BackfillOutcome {
        $type = $this->types->get($item->type);
        if (! $type->takesOpenStatus()) {
            return BackfillOutcome::Refused;
        }

        $kept = $record === RecordKind::Backup
            ? $this->rules->progress($item, $progress)
            : $this->rules->amount($item, $progress);
        $state = MediaUserState::query()
            ->where('user_id', $user->id)
            ->where('media_item_id', $item->id)
            ->first();

        // A converted pause no longer has a counter, even when the reader
        // removed the last issue. A legacy backup must not recreate its prefix.
        $fillsCounter = $type->hasIssues() && $kept !== null && $state?->progress === null;
        if ($fillsCounter && $state !== null) {
            return BackfillOutcome::Differs;
        }
        if (($fillsCounter || $record !== RecordKind::Backup) && $this->issues->hasIndividualHistory($user, $item)) {
            return BackfillOutcome::Differs;
        }

        if ($state !== null) {
            if ($state->status !== $status || ($record === RecordKind::Backup && $state->progress !== null && $kept !== null && $state->progress !== $kept)) {
                return BackfillOutcome::Differs;
            }

            if ($state->progress === null && $kept !== null) {
                // Filling a missing counter from a backup must not move a
                // local pause into the year of the restore.
                $state->timestamps = $record !== RecordKind::Backup;
                $state->update(['progress' => $kept]);
                Event::dispatch(new ProgressLogged(userId: $user->id, source: $this->mutations->current(), itemId: $item->id, added: null, set: $kept, progress: $kept));
            }

            return BackfillOutcome::Present;
        }

        // The backup describes what is open alongside its history. Only a
        // later closure already on this account can rule that attempt out.
        $at = $updatedAt ?? $setAt;
        if ($at === null ? $this->attempts->current($user, $item) !== null : $this->closedAfter($user, $item, $at, $batch, $record)) {
            return BackfillOutcome::Refused;
        }

        MediaUserState::query()->create([
            'user_id' => $user->id,
            'media_item_id' => $item->id,
            'status' => $status,
            'progress' => $kept,
            ...$this->rules->timestamps($setAt ?? $updatedAt, $updatedAt),
        ]);

        Event::dispatch(new MediaStatusChanged(
            userId: $user->id,
            source: $this->mutations->current(),
            itemId: $item->id,
            status: $status,
            previous: null,
        ));

        return BackfillOutcome::Written;
    }

    private function closedAfter(User $user, MediaItem $item, CarbonImmutable $at, BackfillBatch $batch, RecordKind $record): bool
    {
        $cycleId = $this->rules->cycleAt($user, $this->hierarchy->rootOf($item), $at);

        return $this->rules->completedAfter($user, $item, $cycleId, $at, $batch, $record)
            || $this->rules->droppedAfter($user, $item, $cycleId, $at, $record === RecordKind::Backup ? $batch : null);
    }
}
