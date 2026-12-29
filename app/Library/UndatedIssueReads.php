<?php

namespace App\Library;

use App\Catalog\IssueOrder;
use App\Enums\PlayOutcome;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Support\Numbers;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Old issue counters identify the first N issues in cycle one, without a reading date. */
final class UndatedIssueReads
{
    /** @return array{issues_mapped: true, prior_attempt: Expression} */
    public static function historicalFields(): array
    {
        return [
            'issues_mapped' => true,
            'prior_attempt' => DB::raw("case when outcome = '".PlayOutcome::Dropped->value."' then 1 else 0 end"),
        ];
    }

    /** Restoring an incomplete backup must keep these references available for a retry. */
    public static function pending(): Builder
    {
        return DB::table('issue_read_references')->where('state', IssueReadReferenceState::Pending);
    }

    /** Readings of an open attempt carry their own cost rather than a dated entry's. */
    public static function unlinked(): Builder
    {
        return DB::table('undated_issue_reads as reads')
            ->join('media_items as parts', 'parts.id', '=', 'reads.media_item_id')
            ->whereNull('reads.play_id');
    }

    /** A completion without an amount covers the whole list, even if its length is not known yet. */
    public static function count(?MediaUserState $state, ?Play $last, ?int $length): ?int
    {
        if ($state !== null) {
            return Attempts::counted($state->progress);
        }
        if ($last === null || $last->issues_mapped || $last->prior_attempt) {
            return null;
        }

        if ($last->amount !== null) {
            return Attempts::counted($last->amount);
        }

        return $last->outcome === PlayOutcome::Completed ? ($length ?? 0) : null;
    }

    /** @param iterable<int> $ids
     * @return list<int>
     */
    public static function among(User $user, iterable $ids): array
    {
        return Numbers::ints(DB::table('undated_issue_reads')->where('user_id', $user->id)
            ->whereIntegerInRaw('media_item_id', [...$ids])->pluck('media_item_id'));
    }

    /**
     * Only the newest attempt represents current progress. Older completions
     * still belong to history, even after the last mapped issue is removed.
     *
     * @param  array<int, int>  $totals  series id => length
     * @return array<int, array{count: int, play: ?Play}>
     */
    public static function prefixes(User $user, array $totals): array
    {
        if ($totals === []) {
            return [];
        }

        $open = MediaUserState::query()->where('user_id', $user->id)
            ->whereIn('media_item_id', array_keys($totals))->get()->keyBy('media_item_id');
        $last = Play::query()->where('user_id', $user->id)->whereNull('watch_cycle_id')->forCurrentAttempt()
            ->whereIn('media_item_id', array_keys($totals))->newestFirst()->get()->unique('media_item_id')->keyBy('media_item_id');

        $openCounters = $open->filter(fn (MediaUserState $state): bool => $state->progress !== null)->keys();
        $mapped = $openCounters->isEmpty() ? [] : array_flip(Numbers::ints(self::unlinked()->where('reads.user_id', $user->id)
            ->whereIn('parts.parent_id', $openCounters)->distinct()->pluck('parts.parent_id')));

        $prefixes = [];
        foreach (array_diff_key($totals, $mapped) as $id => $length) {
            $play = $last->get($id);
            $state = $open->get($id);
            $count = self::count($state, $play, $length);

            if ($count !== null) {
                $prefixes[$id] = ['count' => $count, 'play' => $state === null ? $play : null];
            }
        }

        return $prefixes;
    }

    /**
     * Only a complete order can be exported or explicitly withdrawn as individual reads.
     *
     * @param  array<int, int>  $totals
     * @return array<int, array{count: int, play: ?Play}>
     */
    public static function confirmed(User $user, array $totals): array
    {
        return self::confirmedPrefixes(self::prefixes($user, $totals), $totals);
    }

    /**
     * An offline reset can withdraw a volume counter without ever knowing
     * its issues. A later pause or drop can also hide an older completion.
     * In either case only the volume's own reference is known.
     *
     * @return list<string>
     */
    public static function referencesForReset(User $user, MediaItem $series, ?int $length): array
    {
        $totals = [$series->id => $length ?? 0];
        $prefixes = self::prefixes($user, $totals);
        $count = self::confirmedPrefixes($prefixes, $totals)[$series->id]['count'] ?? null;
        if ($count !== null) {
            $parts = $series->listedChildren()->limit($count)->get(['provider_ref']);

            return array_values($parts->map(fn (MediaItem $issue): string => $issue->provider_ref)->all());
        }

        $removed = $prefixes !== [] || Play::query()->where('user_id', $user->id)->where('media_item_id', $series->id)
            ->whereNull('watch_cycle_id')->where('issues_mapped', false)->where('outcome', PlayOutcome::Completed)->exists();

        return $removed ? [$series->provider_ref] : [];
    }

    /**
     * A reset needs to distinguish an unconfirmed counter from no counter at all.
     *
     * @param  array<int, array{count: int, play: ?Play}>  $prefixes
     * @param  array<int, int>  $totals
     * @return array<int, array{count: int, play: ?Play}>
     */
    private static function confirmedPrefixes(array $prefixes, array $totals): array
    {
        $confirmed = [];
        foreach (IssueOrder::complete(array_intersect_key($totals, $prefixes)) as $id => $total) {
            if ($prefixes[$id]['count'] <= $total) {
                $confirmed[$id] = $prefixes[$id];
            }
        }

        return $confirmed;
    }

    /**
     * @param  array<int, list<int>>  $series  issue ids in reading order, keyed by series id
     * @param  list<int>  $counterOnly  series whose local order cannot identify the first N issues
     * @return list<int>
     */
    public static function resolved(User $user, array $series, array $counterOnly): array
    {
        if ($series === []) {
            return [];
        }

        $ids = self::among($user, array_merge(...array_values($series)));
        $series = array_diff_key($series, array_flip($counterOnly));
        foreach (self::prefixes($user, array_map(count(...), $series)) as $root => $prefix) {
            array_push($ids, ...array_slice($series[$root], 0, $prefix['count']));
        }

        return array_values(array_unique($ids));
    }
}
