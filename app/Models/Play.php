<?php

namespace App\Models;

use App\Accounts\UserCalendar;
use App\Enums\PlayOutcome;
use App\Library\MutationSource;
use App\Library\PlayDatePrecision;
use Database\Factories\PlayFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One CLOSED attempt at a position (movie / episode / game / show root):
 * completed = a full viewing / playthrough, dropped = an abandoned attempt.
 * The play log is the only source of truth for history; "watched" derives
 * from completed plays alone, while ANY play resolves the position for
 * Up Next (a skipped episode is deliberately settled, not pending).
 *
 * @property bool $prior_attempt a historical drop superseded by a separate reading
 * @property bool $issues_mapped
 * @property list<string>|null $pending_issue_refs unresolved issue references from a partial restore
 * @property int $id
 * @property int $user_id
 * @property int $media_item_id
 * @property int|null $watch_cycle_id null denotes the implicit initial cycle
 * @property Carbon $watched_at moment the attempt closed
 * @property PlayDatePrecision $date_precision how much of that moment the date tells
 * @property PlayOutcome $outcome
 * @property int|null $amount real cost of the attempt in the type's progress unit (games: minutes)
 * @property string|null $source where the entry came in from ({@see MutationSource::value()}); null when that was never kept
 * @property-read MediaItem $mediaItem
 */
class Play extends Model
{
    /** @use HasFactory<PlayFactory> */
    use HasFactory;

    protected $guarded = [];

    /** The column's default, so a row built in memory reads the same before it is saved. */
    protected $attributes = [
        'date_precision' => 'exact',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'watch_cycle_id' => 'integer',
            'watched_at' => 'datetime',
            'date_precision' => PlayDatePrecision::class,
            'outcome' => PlayOutcome::class,
            'amount' => 'integer',
            'issues_mapped' => 'boolean',
            'prior_attempt' => 'boolean',
            'pending_issue_refs' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<MediaItem, $this>
     */
    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(MediaItem::class);
    }

    /**
     * @return BelongsTo<WatchCycle, $this>
     */
    public function watchCycle(): BelongsTo
    {
        return $this->belongsTo(WatchCycle::class);
    }

    /**
     * Cycle one is implicit and carries no row of its own.
     */
    public function cycleNumber(): int
    {
        return $this->watchCycle->number ?? 1;
    }

    /**
     * @param  Builder<Play>  $query
     * @return Builder<Play>
     */
    public function scopeInCycle(Builder $query, ?int $cycleId): Builder
    {
        return $cycleId === null
            ? $query->whereNull('watch_cycle_id')
            : $query->where('watch_cycle_id', $cycleId);
    }

    /**
     * A mapped completion lives in the dated history, but individual issues
     * now determine progress. Only the drop of the current attempt can resume.
     *
     * @param  Builder<Play>  $query
     * @return Builder<Play>
     */
    public function scopeForCurrentAttempt(Builder $query): Builder
    {
        return $query->where('prior_attempt', false)
            ->where(fn (Builder $active) => $active->where('issues_mapped', false)->orWhere('outcome', PlayOutcome::Dropped));
    }

    /**
     * A diary day has no instant to convert. Give it noon on this calendar
     * for ordering and range comparisons, leaving the original stamp intact.
     *
     * @param  Builder<Play>  $query
     * @return Builder<Play>
     */
    public function scopeOnCalendar(Builder $query, UserCalendar $calendar): Builder
    {
        $dated = DB::table('plays')->select('plays.*')
            ->selectRaw('case when date_precision = ? then calendar_noon(watched_at, ?) else watched_at end as calendar_at', [
                PlayDatePrecision::Day->value, $calendar->timezone,
            ]);

        return $query->fromSub($dated, 'plays');
    }

    /**
     * One user's entries on one position, newest first.
     *
     * @param  Builder<Play>  $query
     * @return Builder<Play>
     */
    public function scopeHistoryOf(Builder $query, User $user, MediaItem $item): Builder
    {
        return $query->where('user_id', $user->id)->where('media_item_id', $item->id)->newestFirst();
    }

    /**
     * The order a history reads in. Marking a season watched dates all its
     * episodes alike, so the later entry breaks the tie and a page boundary
     * stays put.
     *
     * @param  Builder<Play>  $query
     * @return Builder<Play>
     */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('plays.watched_at')->orderByDesc('plays.id');
    }
}
