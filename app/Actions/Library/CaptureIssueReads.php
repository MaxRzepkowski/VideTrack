<?php

namespace App\Actions\Library;

use App\Catalog\IssueOrder;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Catalog\ProviderException;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Events\Media\IssueOrderChanging;
use App\Library\Events\IssueReadsRestored;
use App\Library\Events\PlayAmountChanged;
use App\Library\IssueReadReferenceState;
use App\Library\MutationContext;
use App\Library\UndatedIssueReads;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Preserve the first N issue identities before an individual write or a catalog reorder. */
final readonly class CaptureIssueReads
{
    public function __construct(
        private MediaTypeRegistry $types,
        private ProgressTotals $totals,
        private MutationContext $mutations,
    ) {}

    /**
     * @param  User|list<int>  $readers  The acting reader, or everyone affected by an order change.
     */
    public function execute(User|array $readers, MediaItem $series, ?int $cycleId = null, ?IssueOrderChanging $orderChange = null): void
    {
        if ($cycleId !== null || $readers === [] || ! $this->types->hasIssues($series->type)) {
            return;
        }

        $ids = $readers instanceof User ? [$readers->id] : $readers;
        DB::transaction(function () use ($ids, $series, $orderChange): void {
            $previousLength = $orderChange?->indexedLength;
            $states = MediaUserState::query()->whereIntegerInRaw('user_id', $ids)
                ->where('media_item_id', $series->id)->get()->keyBy('user_id');
            $history = Play::query()->whereIntegerInRaw('user_id', $ids)->where('media_item_id', $series->id)
                ->whereNull('watch_cycle_id')->forCurrentAttempt()->newestFirst()
                ->get(['id', 'user_id', 'outcome', 'amount', 'issues_mapped', 'prior_attempt'])->groupBy('user_id');
            $length = $this->totals->of($series);
            $mapped = $states->isEmpty() ? [] : array_flip(Numbers::ints(UndatedIssueReads::unlinked()
                ->whereIntegerInRaw('reads.user_id', $ids)->where('parts.parent_id', $series->id)->distinct()->pluck('reads.user_id')));

            $open = $closed = $amounts = $earlier = $changed = [];
            $needed = null;
            foreach ($ids as $id) {
                $state = $states->get($id);
                $attempts = $history->get($id);
                $last = $state === null ? $attempts?->first() : null;
                $count = $state !== null && isset($mapped[$id]) ? null : UndatedIssueReads::count($state, $last, $length);

                // A count-only refresh can preserve a whole reading's length,
                // but cannot assign it any individual issue identities yet.
                if ($last?->outcome === PlayOutcome::Completed && $last->amount === null) {
                    $amounts[$id] = $last->id;
                }
                if ($previousLength === 0 || ($previousLength !== null && $count !== null && $count > $previousLength)) {
                    // A reader ahead of the old list also waits for the incoming one.
                    continue;
                }

                if ($count !== null) {
                    $needed = max($needed ?? 0, $count);
                    if ($last !== null) {
                        $closed[] = $last->id;
                    } elseif ($state !== null) {
                        $open[] = $state->id;
                    }
                    $changed[$id] = true;
                }

                foreach ($attempts ?? [] as $attempt) {
                    if ($attempt !== $last && ! $attempt->issues_mapped) {
                        $earlier[] = $attempt->id;
                        $changed[$id] = true;
                    }
                }
            }

            // Validate before closing any earlier attempt. A partial list
            // cannot prove that the first N issues are the ones on file.
            if ($needed !== null && $previousLength === null) {
                $length ??= $series->listedChildren()->count();
                if ($needed > $length || IssueOrder::complete([$series->id => $length]) === []) {
                    throw ProviderException::unusableAnswer($series->provider, 'issues');
                }
            }

            $this->preserveHistory($series, $length, $amounts, $earlier, $orderChange);
            if ($needed !== null) {
                $this->link($series, $open, $closed);
            }

            foreach (array_keys($changed) as $id) {
                Event::dispatch(new IssueReadsRestored(
                    $id, $this->mutations->current(), $series->id, duringIssueReorder: $orderChange !== null,
                ));
            }
        });
    }

    /**
     * Preserve the cost of each reading and keep earlier attempts in history
     * when the current drop is resumed.
     *
     * @param  array<int, int>  $amounts  whole readings without amounts, keyed by user id
     * @param  list<int>  $earlier  play ids
     */
    private function preserveHistory(MediaItem $series, ?int $length, array $amounts, array $earlier, ?IssueOrderChanging $orderChange): void
    {
        if ($amounts !== [] && $length !== null) {
            Play::query()->whereKey(array_values($amounts))->toBase()->update(['amount' => $length]);
            foreach ($amounts as $userId => $playId) {
                Event::dispatch(new PlayAmountChanged(
                    $userId, $this->mutations->current(), $series->id, $series->id, $playId, $length, null,
                    duringIssueReorder: $orderChange !== null,
                ));
            }
        }
        if ($earlier !== []) {
            Play::query()->whereKey($earlier)->toBase()->update([
                'issues_mapped' => true,
                'prior_attempt' => DB::raw("case when outcome = '".PlayOutcome::Dropped->value."' then 1 else 0 end"),
            ]);
        }
    }

    /**
     * Assign all prefixes in a set. A series can have hundreds of issues
     * and several readers when its provider changes the numbering.
     *
     * @param  list<int>  $open  state ids
     * @param  list<int>  $closed  play ids
     */
    private function link(MediaItem $series, array $open, array $closed): void
    {
        $prefixes = DB::table('media_user_states')->whereIntegerInRaw('id', $open)
            ->selectRaw('user_id, progress as length, null as play_id')
            ->unionAll(DB::table('plays')->whereIntegerInRaw('id', $closed)->selectRaw('user_id, amount, id'));

        $reads = DB::query()->fromSub($prefixes, 'prefixes')
            ->join('media_items as parts', 'parts.number', '<=', 'prefixes.length')
            ->where('parts.parent_id', $series->id)->whereNull('parts.gone_at')
            ->whereNotExists(DB::table('issue_read_references as withdrawn')
                ->where('withdrawn.state', IssueReadReferenceState::Removed)
                ->whereColumn('withdrawn.user_id', 'prefixes.user_id')
                ->whereColumn('withdrawn.media_item_id', 'parts.parent_id')
                ->whereColumn('withdrawn.provider_ref', 'parts.provider_ref'))
            ->select(['prefixes.user_id', 'parts.id', 'prefixes.play_id']);
        DB::table('undated_issue_reads')->insertOrIgnoreUsing(['user_id', 'media_item_id', 'play_id'], $reads);

        UndatedIssueReads::pending()->where('media_item_id', $series->id)
            ->whereExists(DB::query()->fromSub($reads, 'linked')
                ->join('media_items as parts', 'parts.id', '=', 'linked.id')
                ->whereColumn('linked.user_id', 'issue_read_references.user_id')
                ->whereColumn('parts.provider_ref', 'issue_read_references.provider_ref'))->delete();

        if ($closed !== []) {
            Play::query()->whereKey($closed)->toBase()->update(['issues_mapped' => true]);
        }
        if ($open !== []) {
            $converted = MediaUserState::query()->whereKey($open);
            (clone $converted)->where('status', MediaUserStatus::OnHold)->toBase()->update(['progress' => null]);
            $converted->where('status', '!=', MediaUserStatus::OnHold)->delete();
        }
    }
}
