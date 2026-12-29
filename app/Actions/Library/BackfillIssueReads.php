<?php

namespace App\Actions\Library;

use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\Data\IssueReadMapping;
use App\Library\Events\IssueReadsRestored;
use App\Library\IssueReadReferenceState;
use App\Library\MutationContext;
use App\Library\UndatedIssueReads;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Support\QueryRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use stdClass;

/** Restore the identities behind a first-cycle counter without inventing dated plays. */
final readonly class BackfillIssueReads
{
    /** Leave room for four bound columns per pending reference. */
    private const INSERT_BATCH = 200;

    public function __construct(
        private MutationContext $mutations,
        private MediaTypeRegistry $types,
    ) {}

    public function execute(User $user, MediaItem $series, IssueReadMapping $mapping, ?Play $legacy = null, ?BackfillBatch $batch = null): BackfillOutcome
    {
        if (! $this->types->hasIssues($series->type) || ($legacy !== null && ($legacy->user_id !== $user->id
            || $legacy->media_item_id !== $series->id || $legacy->watch_cycle_id !== null))) {
            return BackfillOutcome::Refused;
        }

        if ($mapping->priorAttempt && ($legacy?->outcome !== PlayOutcome::Dropped || $mapping->issues !== [] || $mapping->pendingRefs !== [])) {
            return BackfillOutcome::Refused;
        }

        return DB::transaction(fn (): BackfillOutcome => $this->restore($user, $series, $mapping, $legacy, $batch));
    }

    private function restore(User $user, MediaItem $series, IssueReadMapping $mapping, ?Play $legacy, ?BackfillBatch $batch): BackfillOutcome
    {
        // A retry can only fill references missing on this account's first restore.
        // The absence of any other issue can be a deliberate local correction.
        $mapped = $legacy?->issues_mapped === true;
        $pending = array_fill_keys($mapped ? ($legacy->pending_issue_refs ?? []) : $mapping->pendingRefs, true);
        $removed = DB::table('issue_read_references')->where('user_id', $user->id)->where('media_item_id', $series->id)
            ->where('state', IssueReadReferenceState::Removed)->get(['provider_ref'])
            ->mapWithKeys(fn (stdClass $row) => [QueryRow::text($row, 'provider_ref') => true])->all();
        $pending = array_diff_key($pending, $removed);
        $ids = [];
        foreach ($mapping->issues as $issue) {
            if (! $this->types->isIssue($issue->type) || $issue->parent_id !== $series->id) {
                return BackfillOutcome::Refused;
            }
            if (! isset($removed[$issue->provider_ref]) && (! $mapped || isset($pending[$issue->provider_ref]))) {
                $ids[$issue->provider_ref] = $issue->id;
                unset($pending[$issue->provider_ref]);
            }
        }

        if ($mapped && $ids === []) {
            return BackfillOutcome::Present;
        }

        $added = $this->store($user, array_values($ids), $legacy);
        $changed = $added > 0;
        foreach (array_chunk(array_keys($ids), self::INSERT_BATCH) as $refs) {
            $resolved = UndatedIssueReads::pending()->where('user_id', $user->id)
                ->where('media_item_id', $series->id)->whereIn('provider_ref', $refs)->delete();
            $changed = $resolved > 0 || $changed;
        }
        if ($legacy === null) {
            foreach (array_chunk(array_keys($pending), self::INSERT_BATCH) as $refs) {
                $saved = DB::table('issue_read_references')->insertOrIgnore(array_map(fn (string $ref) => [
                    'user_id' => $user->id, 'media_item_id' => $series->id, 'provider_ref' => $ref,
                    'state' => IssueReadReferenceState::Pending->value,
                ], $refs));
                $changed = $saved > 0 || $changed;
            }
        } else {
            $legacy->timestamps = false;
            $legacy->update([
                'issues_mapped' => true,
                'pending_issue_refs' => $pending === [] ? null : array_keys($pending),
                'prior_attempt' => $mapping->priorAttempt,
            ]);
            $changed = true;
        }
        if ($changed) {
            Event::dispatch(new IssueReadsRestored($user->id, $this->mutations->current(), $series->id));
        }
        $batch?->addedUndatedReads($added);

        return BackfillOutcome::ofChange($changed);
    }

    /**
     * Keep each issue once in the first cycle, even if a backup is restored again.
     *
     * @param  list<int>  $ids
     */
    private function store(User $user, array $ids, ?Play $play = null): int
    {
        $added = 0;
        foreach (array_chunk($ids, self::INSERT_BATCH) as $chunk) {
            $added += DB::table('undated_issue_reads')->insertOrIgnore(array_map(fn (int $id) => [
                'user_id' => $user->id, 'media_item_id' => $id, 'play_id' => $play?->id,
            ], $chunk));
        }

        return $added;
    }
}
