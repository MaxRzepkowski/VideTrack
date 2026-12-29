<?php

namespace App\Integrations\Import;

use App\Actions\Library\CaptureIssueReads;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Library\BackfillOutcome;
use App\Library\IssueReadings;
use App\Library\UndatedIssueReads;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\ExternalServiceException;
use Closure;
use Illuminate\Support\Facades\DB;

/** Preserve the account's own first reading before merging an incoming issue or cycle. */
final class ImportIssueHistory
{
    /** @var array<int, bool> a volume is converted once per run, or left untouched if its index is incomplete */
    private array $prepared = [];

    public function __construct(
        private readonly MediaTypeRegistry $types,
        private readonly ProgressTotals $totals,
        private readonly IssueReadings $readings,
        private readonly CaptureIssueReads $capture,
    ) {}

    /** @param Closure(): BackfillOutcome $write */
    public function write(ImportRun $run, MediaItem $item, Closure $write): ?BackfillOutcome
    {
        $series = $this->types->isIssue($item->type) ? $item->parent : $item;
        if ($series === null || ! $this->types->hasIssues($series->type)) {
            return $write();
        }

        if (isset($this->prepared[$series->id])) {
            if ($this->prepared[$series->id]) {
                return $write();
            }

            $run->missedAgain(false);

            return null;
        }

        try {
            // A file can begin with an empty second cycle, before any issue
            // prompts an index lookup. Do not fetch inside the transaction.
            $required = $this->readingOrderNeeded($run->user, $series);
            if ($required !== null) {
                $run->ensureReadingOrder($series, $required);
            }

            $outcome = DB::transaction(function () use ($run, $series, $write): BackfillOutcome {
                // A repeat restore must not map another historical attempt
                // over individual readings already imported for this volume.
                if (! $this->readings->hasIndividualHistory($run->user, $series)
                    || MediaUserState::query()->where('user_id', $run->user->id)->where('media_item_id', $series->id)->where('progress', '>', 0)->exists()) {
                    $this->capture->execute($run->user, $series);
                }

                return $write();
            });
        } catch (ExternalServiceException $e) {
            $this->prepared[$series->id] = false;
            $run->notPlaced($series->title, $e);

            return null;
        }

        $this->prepared[$series->id] = true;

        return $outcome;
    }

    private function readingOrderNeeded(User $user, MediaItem $series): ?int
    {
        $open = MediaUserState::query()->where('user_id', $user->id)->where('media_item_id', $series->id)->first();
        $last = $open === null ? Play::query()->historyOf($user, $series)
            ->whereNull('watch_cycle_id')->forCurrentAttempt()->first() : null;
        $total = $this->totals->of($series);
        $count = UndatedIssueReads::count($open, $last, $total);

        return $count === null ? null : max($count, $total ?? 0);
    }
}
