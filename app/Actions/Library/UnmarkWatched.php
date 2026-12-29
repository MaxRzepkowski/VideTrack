<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Enums\PlayOutcome;
use App\Library\Data\ExpectedCycle;
use App\Library\Events\IssueReadsRemoved;
use App\Library\Events\MediaStatusChanged;
use App\Library\Events\PlayRemoved;
use App\Library\IssueReadReferenceState;
use App\Library\LibraryProjector;
use App\Library\MutationContext;
use App\Library\UndatedIssueReads;
use App\Library\WatchCycleResolver;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The downward unmark cascade — symmetric to marking:
 * a position becomes unwatched in the active cycle, so that cycle's entries
 * are deleted — plays of every playable descendant AND drops sitting on the
 * item or its container nodes (a skipped season must not keep a "reset" show
 * in progress forever). Earlier cycles remain immutable history. The UI
 * confirms the active-cycle count beforehand.
 * Specials stay untouched when unmarking a show, exactly like when marking.
 */
final readonly class UnmarkWatched
{
    /** Keep each upsert below SQLite's parameter limit, including complete play rows. */
    private const REFERENCE_BATCH = 200;

    private const PLAY_BATCH = 40;

    public function __construct(
        private RememberUndoneDrops $remember,
        private CaptureIssueReads $capture,
        private MediaTypeRegistry $types,
        private ProgressTotals $totals,
        private Hierarchy $hierarchy,
        private WatchCycleResolver $cycles,
        private MutationContext $mutations,
        private LibraryProjector $projector,
    ) {}

    /**
     * @return int number of plays deleted
     */
    public function execute(User $user, MediaItem $item, ?ExpectedCycle $expectedCycle = null): int
    {
        $root = $this->hierarchy->rootOf($item);
        $ids = array_values($this->hierarchy->cascadeIds($item)->all());

        // One click, one projection: the status and play events it announces
        // all move the same title.
        return $this->projector->deferring($user, fn (): int => DB::transaction(function () use ($user, $item, $root, $ids, $expectedCycle): int {
            $cycleId = $this->cycles->activeFor($user, $root, $expectedCycle)?->id;

            $preserved = [];
            if ($item->id !== $root->id) {
                $this->capture->execute($user, $root, $cycleId);
            } elseif ($cycleId === null && $this->types->hasIssues($root->type)) {
                $preserved = $this->preserveEarlierAttempts($user, $root);
            }
            if ($cycleId === null && $this->types->hasIssues($root->type) && $this->clearUndated($user, $item, $root, $ids)) {
                Event::dispatch(new IssueReadsRemoved($user->id, $this->mutations->current(), $root->id));
            }

            // Symmetric to marking: unmarking resets THIS item to a clean
            // slate, so its own open-attempt state (on_hold / in-progress
            // counter) is cleared alongside its plays. (Setting on_hold with no
            // plays remains a valid standalone status elsewhere.)
            $states = MediaUserState::query()
                ->where('user_id', $user->id)
                ->whereIn('media_item_id', $ids)
                ->get();

            MediaUserState::query()->whereKey($states->modelKeys())->delete();

            foreach ($states as $state) {
                Event::dispatch(new MediaStatusChanged(
                    userId: $user->id,
                    source: $this->mutations->current(),
                    itemId: $state->media_item_id,
                    status: null,
                    previous: $state->status,
                ));
            }

            // Collected before the delete: the event names the entries that
            // disappeared, and afterwards there is nothing left to name.
            $entries = Play::query()->where('user_id', $user->id)
                ->whereIn('media_item_id', $ids)->inCycle($cycleId)->whereNotIn('id', $preserved);
            $playIds = collect(Numbers::ints((clone $entries)->pluck('id')));

            if ($playIds->isEmpty()) {
                return 0;
            }

            $this->remember->execute($user, $entries->where('outcome', PlayOutcome::Dropped)->get());
            Play::query()->whereKey($playIds)->delete();

            Event::dispatch(new PlayRemoved(
                userId: $user->id,
                source: $this->mutations->current(),
                itemId: $item->id,
                rootId: $root->id,
                playIds: array_values($playIds->all()),
            ));

            return $playIds->count();
        }));
    }

    /**
     * Legacy rereads shared the first cycle. Keep their dated history when
     * clearing the active attempt, even if the issue index is unavailable.
     *
     * @return list<int> play ids outside the reset
     */
    private function preserveEarlierAttempts(User $user, MediaItem $series): array
    {
        $attempts = Play::query()->historyOf($user, $series)->inCycle(null)->get();
        if ($attempts->isEmpty()) {
            return [];
        }

        $open = MediaUserState::query()->where('user_id', $user->id)->where('media_item_id', $series->id)->exists();
        $linked = array_flip(Numbers::ints(DB::table('undated_issue_reads')
            ->whereIntegerInRaw('play_id', $attempts->modelKeys())->distinct()->pluck('play_id')));
        $earlier = $preserved = [];
        foreach ($attempts as $play) {
            if ($play->prior_attempt || ($play->issues_mapped && $play->outcome === PlayOutcome::Completed)) {
                if (! isset($linked[$play->id]) && empty($play->pending_issue_refs)) {
                    $preserved[] = $play->id;
                }
            } elseif (! $open) {
                $open = true;
            } else {
                $earlier[] = $play->id;
            }
        }
        if ($earlier !== []) {
            Play::query()->whereKey($earlier)->toBase()->update(UndatedIssueReads::historicalFields());
        }

        return [...$preserved, ...$earlier];
    }

    /**
     * A repeated restore must respect this correction, including any parts that
     * were missing from the catalog when a whole series was cleared.
     *
     * @param  list<int>  $ids
     */
    private function clearUndated(User $user, MediaItem $item, MediaItem $root, array $ids): bool
    {
        $pending = UndatedIssueReads::pending()->where('user_id', $user->id)->where('media_item_id', $root->id);
        if ($item->id !== $root->id) {
            $pending->where('provider_ref', $item->provider_ref);
        }

        $removed = $pending->update(['state' => IssueReadReferenceState::Removed->value]);
        $reads = DB::table('undated_issue_reads')->where('user_id', $user->id)->whereIntegerInRaw('media_item_id', $ids);
        $parts = MediaItem::query()->whereIn('id', (clone $reads)->select('media_item_id'))->get(['id', 'provider_ref']);
        $refs = $this->withdrawPending($user, $item, $root);
        foreach ($parts as $part) {
            $refs[$part->provider_ref] = true;
        }

        $withdrawn = array_keys($refs);
        if ($item->is($root)) {
            $withdrawn = array_unique([...$withdrawn, ...UndatedIssueReads::referencesForReset($user, $root, $this->totals->of($root))]);
        }

        foreach (array_chunk($withdrawn, self::REFERENCE_BATCH) as $batch) {
            DB::table('issue_read_references')->upsert(array_map(fn (string $ref) => [
                'user_id' => $user->id, 'media_item_id' => $root->id, 'provider_ref' => $ref,
                'state' => IssueReadReferenceState::Removed->value,
            ], $batch), ['user_id', 'media_item_id', 'provider_ref'], ['state']);
        }

        $reads->delete();

        return $withdrawn !== [] || $removed > 0;
    }

    /**
     * A pending read on a closed attempt can return to the catalog before
     * another import. Removing it must also remove it from the next export.
     *
     * @return array<string, true>
     */
    private function withdrawPending(User $user, MediaItem $item, MediaItem $root): array
    {
        $series = $item->is($root);
        $attempts = Play::query()->where('user_id', $user->id)->where('media_item_id', $root->id)
            ->inCycle(null)->whereNotNull('pending_issue_refs')->get();
        $refs = $changed = [];
        foreach ($attempts as $play) {
            $remaining = [];
            foreach ($play->pending_issue_refs ?? [] as $ref) {
                if ($series || $ref === $item->provider_ref) {
                    $refs[$ref] = true;
                } else {
                    $remaining[] = $ref;
                }
            }

            if (! $series && $remaining !== $play->pending_issue_refs) {
                $play->pending_issue_refs = $remaining ?: null;
                $changed[] = $play->getAttributes();
            }
        }

        foreach (array_chunk($changed, self::PLAY_BATCH) as $batch) {
            Play::query()->toBase()->upsert($batch, ['id'], ['pending_issue_refs']);
        }

        return $refs;
    }
}
