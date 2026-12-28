<?php

namespace App\Actions\Library;

use App\Catalog\Hierarchy;
use App\Catalog\MediaTypeRegistry;
use App\Enums\PlayOutcome;
use App\Library\Attempts;
use App\Library\BackfillBatch;
use App\Library\BackfillOutcome;
use App\Library\BackfillRules;
use App\Library\Events\PlayAmountChanged;
use App\Library\Events\PlayRecorded;
use App\Library\MutationContext;
use App\Library\MutationSource;
use App\Library\PlayDatePrecision;
use App\Library\PlayDating;
use App\Library\RecordKind;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * A viewing (or an abandoned attempt) from the user's history elsewhere — an
 * import, a restored backup. It is added as a dated fact, never as a click:
 *
 * - a backup lists every attempt, including ties. It restores each in
 *   order and leaves the account's open attempts and drops alone;
 * - for other sources the same entry again (item, moment, cycle) is not added twice, so a file
 *   imports any number of times; a counter the first import lacked fills in;
 *   an entry without a date, or dated only by the source's last activity
 *   ({@see PlayDating}), is any entry of its outcome the item holds, whichever
 *   cycle: the release date it stands on (or now) can be gained or moved by
 *   the provider later, and the last activity moves with each export, so
 *   either would make a second entry, or carry an old viewing into a rewatch
 *   begun since; it lands in the cycle of that date only when the item holds
 *   none;
 * - it lands in the cycle under way on its date, or in the cycle its source
 *   numbers explicitly (a backup: 1 is the first cycle, whatever began after
 *   it; a later cycle is made — and announced — by its first viewing when the
 *   file did not bring the cycle itself);
 * - it settles only what the library learned of before the viewing
 *   happened: an earlier pause closes, an earlier drop of the show (or of a
 *   season, once the season is fully watched, as a click lifts it) lifts,
 *   its logged sessions frozen into the viewing as a click freezes them;
 *   anything newer stands;
 * - unlike a click it never reopens a dropped attempt of the item itself:
 *   the history keeps both entries ({@see MarkWatched} completes in place).
 */
final readonly class BackfillPlay
{
    public function __construct(
        private MediaTypeRegistry $types,
        private Hierarchy $hierarchy,
        private Attempts $attempts,
        private BackfillRules $rules,
        private BackfillCycle $cycles,
        private MutationContext $mutations,
    ) {}

    /**
     * @param  CarbonImmutable|null  $at  null when the source gives no date
     * @param  int|null  $cycle  the cycle's number as the source gives it; null places the entry by its date
     * @param  PlayDating  $dating  whether $at tells this entry from another
     * @param  MutationSource|null  $source  where the entry first came in, when the history being restored still knows (a backup); null stamps the traffic writing it now
     * @param  PlayDatePrecision  $precision  how much of $at the source knows; a date it did not give is a moment, as a click's
     */
    public function execute(
        User $user,
        MediaItem $item,
        ?CarbonImmutable $at,
        PlayOutcome $outcome = PlayOutcome::Completed,
        ?int $amount = null,
        ?int $cycle = null,
        PlayDating $dating = PlayDating::Viewing,
        ?MutationSource $source = null,
        PlayDatePrecision $precision = PlayDatePrecision::Exact,
        ?BackfillBatch $batch = null,
        RecordKind $record = RecordKind::History,
    ): BackfillOutcome {
        // A cycle the entry makes and the entry itself go together: a retried
        // import must not meet a cycle without the viewing that made it.
        return DB::transaction(fn (): BackfillOutcome => $this->write($user, $item, $at, $outcome, $amount, $cycle, $dating, $source, $precision, $batch, $record));
    }

    private function write(
        User $user,
        MediaItem $item,
        ?CarbonImmutable $at,
        PlayOutcome $outcome,
        ?int $amount,
        ?int $cycle,
        PlayDating $dating,
        ?MutationSource $source,
        PlayDatePrecision $precision,
        ?BackfillBatch $batch,
        RecordKind $record,
    ): BackfillOutcome {
        $backup = $record === RecordKind::Backup ? $batch : null;
        $undated = $at === null || $dating === PlayDating::Activity;
        $precision = $at === null ? PlayDatePrecision::Exact : $precision;
        $at = $at === null ? WatchedAt::releaseDateOrNow()->of($item) : $precision->stamp($at);
        $chain = $this->hierarchy->ancestry($item);
        $root = $chain[count($chain) - 1];
        $cycleId = match (true) {
            $cycle === null => $this->rules->cycleAt($user, $root, $at),
            $cycle >= 2 => $this->numberedCycle($user, $root, $cycle, $at),
            // The first cycle is the implicit one, whatever began after it.
            default => null,
        };
        $kept = $this->rules->amount($item, $amount);

        $existing = $backup === null
            ? $this->existingPlay($user, $item, $undated ? null : $at, $outcome, $cycle, $cycleId)
            : $backup->matchPlay($user, $item, $cycleId, $at, $precision, $outcome, $kept, $source);

        if ($existing instanceof BackfillOutcome) {
            return $existing;
        }

        if ($existing !== null && $backup !== null && (($kept !== null && $existing->amount !== null && $existing->amount !== $kept)
            || ($source !== null && $existing->source !== $source->value()))) {
            return BackfillOutcome::Differs;
        }

        if ($existing !== null) {
            // Filling a missing counter is not overwriting: a re-import fills a
            // counter an earlier import lacked.
            if ($existing->amount === null && $kept !== null) {
                $existing->update(['amount' => $kept]);
                Event::dispatch(new PlayAmountChanged(userId: $user->id, source: $this->mutations->current(), itemId: $item->id, rootId: $root->id, playId: $existing->id, amount: $kept, previous: null));
            }

            return BackfillOutcome::Present;
        }

        $row = [
            'user_id' => $user->id,
            'media_item_id' => $item->id,
            'watch_cycle_id' => $cycleId,
            'watched_at' => $at,
            'date_precision' => $precision,
            'outcome' => $outcome,
            'source' => ($source ?? $this->mutations->current())->value(),
            'amount' => $kept,
        ];

        $play = $backup === null && $outcome === PlayOutcome::Completed
            ? $this->settlingOlder($user, $item, $root, $chain, $cycleId, $at, $row)
            : Play::query()->create($row);

        $batch?->added($play);
        Event::dispatch(PlayRecorded::of($user->id, $this->mutations->current(), $item, $root, [$play]));

        return BackfillOutcome::Written;
    }

    private function existingPlay(User $user, MediaItem $item, ?CarbonImmutable $at, PlayOutcome $outcome, ?int $cycle, ?int $cycleId): ?Play
    {
        $plays = Play::query()->where('user_id', $user->id)->where('media_item_id', $item->id);

        // An entry without a date of its own cannot say which cycle it was in either.
        if ($at !== null || $cycle !== null) {
            $plays->inCycle($cycleId);
        }

        return $at === null
            ? $plays->where('outcome', $outcome->value)->first()
            : $plays->whereIn('watched_at', BackfillRules::stampsOf($at))->first();
    }

    /**
     * The viewing written with what a click on that day would have settled,
     * as far as the library learned of it before the viewing happened: an
     * open state last changed earlier closes, a drop of the show (or of a
     * season the viewing completes) recorded earlier lifts. A drop or a pause
     * the library learned of later is the newer fact and stands — so a backup
     * restores as it was taken, and one file telling both a viewing and the
     * status the title is in now keeps the status. A pause is dated by its
     * last change, a drop by when it was written: a drop given the release
     * date as its day was still clicked after the viewings.
     *
     * @param  list<MediaItem>  $chain  the item and its ancestors
     * @param  array<string, mixed>  $row
     */
    private function settlingOlder(
        User $user,
        MediaItem $item,
        MediaItem $root,
        array $chain,
        ?int $cycleId,
        CarbonImmutable $at,
        array $row,
    ): Play {
        $states = MediaUserState::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', array_unique([$item->id, $root->id]))
            ->where('updated_at', '<', $at)
            ->get(['id', 'media_item_id', 'progress']);

        $row['amount'] ??= $this->rules->amount($item, $states->firstWhere('media_item_id', $item->id)?->progress);

        $containers = array_values(array_filter($chain, fn (MediaItem $node): bool => ! $this->types->get($node->type)->playable));
        $drops = $containers === [] ? collect() : Play::query()
            ->where('user_id', $user->id)
            ->whereIn('media_item_id', array_map(fn (MediaItem $node): int => $node->id, $containers))
            ->where('outcome', PlayOutcome::Dropped->value)
            ->where('created_at', '<', $at)
            ->inCycle($cycleId)
            ->get(['id', 'media_item_id']);

        $play = Play::query()->create($row);

        if ($states->isEmpty() && $drops->isEmpty()) {
            return $play;
        }

        MediaUserState::query()->whereKey($states->modelKeys())->delete();

        foreach ($containers as $container) {
            $ids = $drops->where('media_item_id', $container->id)->pluck('id');

            if ($ids->isNotEmpty() && ($container->is($root) || $this->attempts->fullyWatched($user, $container, $cycleId))) {
                Play::query()->whereKey($ids)->delete();
            }
        }

        return $play;
    }

    /**
     * A later cycle the source numbers, made by its first viewing when the file
     * did not bring the cycle itself — announced as a cycle the file did bring.
     */
    private function numberedCycle(User $user, MediaItem $root, int $number, CarbonImmutable $startedAt): ?int
    {
        return $this->cycles->execute($user, $root, $number, $startedAt)?->id;
    }
}
