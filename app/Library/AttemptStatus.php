<?php

namespace App\Library;

use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a new attempt stands when it is added beside the history: open (being
 * played, or paused) or already closed (finished, given up on).
 */
#[TypeScript]
enum AttemptStatus: string
{
    case InProgress = 'in_progress';
    case OnHold = 'on_hold';
    case Completed = 'completed';
    case Dropped = 'dropped';

    /** The open state it starts as; null for an attempt that is already closed. */
    public function open(): ?MediaUserStatus
    {
        return match ($this) {
            self::InProgress => MediaUserStatus::InProgress,
            self::OnHold => MediaUserStatus::OnHold,
            self::Completed, self::Dropped => null,
        };
    }

    /** The entry it closes with; null for an attempt that stays open. */
    public function outcome(): ?PlayOutcome
    {
        return match ($this) {
            self::Completed => PlayOutcome::Completed,
            self::Dropped => PlayOutcome::Dropped,
            self::InProgress, self::OnHold => null,
        };
    }
}
