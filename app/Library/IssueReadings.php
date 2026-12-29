<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Catalog\IssueCatalog;
use App\Catalog\IssueOrder;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressTotals;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;

final readonly class IssueReadings
{
    public function __construct(
        private IssueCatalog $catalog,
        private Attempts $attempts,
        private ProgressTotals $totals,
        private MediaTypeRegistry $types,
        private WatchCycleResolver $cycles,
    ) {}

    /**
     * A library rebuild can precede the first complete catalog answer. The
     * count remains usable then, but no particular issue can be named yet.
     *
     * @param  list<int>  $ids
     * @return array<int, array{read: int, total: ?int, play: ?Play}>
     */
    public function unindexed(User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $totals = [];
        $roots = MediaItem::query()->whereKey($ids)->get(['id', 'type', 'metadata']);
        foreach ($roots as $root) {
            $totals[$root->id] = $this->totals->of($root);
        }
        $lengths = array_map(fn (?int $total): int => $total ?? 0, $totals);
        $missing = array_diff_key($lengths, IssueOrder::complete($lengths));
        if ($missing === []) {
            return [];
        }
        $counters = UndatedIssueReads::prefixes($user, $missing);
        $hasChildren = MediaItem::query()->whereIntegerInRaw('parent_id', array_keys($missing))->distinct()->pluck('parent_id')->flip();
        $result = [];
        foreach (array_keys($missing) as $id) {
            // An incomplete list still carries any reads known by identity.
            if (isset($hasChildren[$id]) && ! isset($counters[$id])) {
                continue;
            }
            $result[$id] = ['read' => $counters[$id]['count'] ?? 0, 'total' => $totals[$id], 'play' => $counters[$id]['play'] ?? null];
        }

        return $result;
    }

    /** A single counter cannot describe either existing reads or their explicit removal. */
    public function hasIndividualHistory(User $user, MediaItem $series): bool
    {
        return $this->types->hasIssues($series->type)
            && ($this->hasReadings($user, $series)
                || DB::table('issue_read_references')->where('user_id', $user->id)->where('media_item_id', $series->id)->exists());
    }

    /** A backup without issue identities must not recreate a withdrawn prefix. */
    public function hasCorrections(User $user, MediaItem $series): bool
    {
        return $this->types->hasIssues($series->type)
            && DB::table('issue_read_references')->where('user_id', $user->id)->where('media_item_id', $series->id)
                ->where('state', IssueReadReferenceState::Removed)->exists();
    }

    private function hasReadings(User $user, MediaItem $series): bool
    {
        $parts = MediaItem::query()->select('id')->where('parent_id', $series->id);

        return $this->cycles->activeFor($user, $series) !== null
            || Play::query()->where('user_id', $user->id)->whereIn('media_item_id', $parts)->exists()
            || DB::table('undated_issue_reads')->where('user_id', $user->id)->whereIn('media_item_id', $parts)->exists()
            || Play::query()->where('user_id', $user->id)->where('media_item_id', $series->id)->where('issues_mapped', true)->exists();
    }

    /** Only the first jump can need a date lookup. Never do HTTP inside the play transaction. */
    public function prepareOpeningGap(User $user, MediaItem $issue): int
    {
        return $this->firstJump($user, $issue) && $this->catalog->prepareEarlier($issue)
            ? count($this->availableEarlier($user, $issue)) : 0;
    }

    /** @return list<int> Recheck local history in the transaction before applying the decision. */
    public function openingGap(User $user, MediaItem $issue): array
    {
        return $this->firstJump($user, $issue) ? $this->availableEarlier($user, $issue) : [];
    }

    private function firstJump(User $user, MediaItem $issue): bool
    {
        if (($issue->number ?? 1) < 2 || ! $this->types->isIssue($issue->type)) {
            return false;
        }
        $series = $issue->parent()->firstOrFail();

        return ! $this->hasReadings($user, $series)
            && ! UndatedIssueReads::pending()->where('user_id', $user->id)->where('media_item_id', $series->id)->exists()
            && $this->attempts->current($user, $series) === null
            && ! MediaUserState::query()->where('user_id', $user->id)->where('media_item_id', $series->id)->where('progress', '>', 0)->exists();
    }

    /** @return list<int> */
    private function availableEarlier(User $user, MediaItem $issue): array
    {
        $today = UserCalendar::of($user)->today();

        return Numbers::ints(MediaItem::query()->where('parent_id', $issue->parent_id)
            ->whereNull('gone_at')->where('number', '<', $issue->number)
            ->orderBy('number')->get(['id', 'type', 'release_date', 'release_time', 'metadata'])
            ->filter(fn (MediaItem $part): bool => $part->hasAired($today))->pluck('id'));
    }
}
