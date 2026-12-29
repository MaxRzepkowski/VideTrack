<?php

namespace App\Integrations\VideTrack\Backup;

use App\Accounts\Preferences\UserPreferences;
use App\Accounts\ProfileField;
use App\Catalog\MediaKind;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Library\MutationSource;
use App\Library\UndatedIssueReads;
use App\Models\Follow;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\User;
use App\Models\WatchCycle;
use App\Support\QueryRow;
use App\Tracking\Events\VisibleEvents;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A user's library read as backup entries, one section at a time and in
 * chunks, so a long history never sits in memory whole. The backup writes
 * every section; the spreadsheet downloads read the one they show.
 */
final readonly class BackupEntries
{
    private const CHUNK = 500;

    public function __construct(private VisibleEvents $events) {}

    /**
     * @return Generator<int, BackupEntry>
     */
    public function section(User $user, BackupSection $section): Generator
    {
        return match ($section) {
            BackupSection::Profile => $this->profile($user),
            BackupSection::Preferences => $this->preferences($user),
            BackupSection::Cycles => $this->cycles($user),
            BackupSection::UndatedIssueReads => $this->undatedIssueReads($user),
            BackupSection::Follows => $this->follows($user),
            BackupSection::Plays => $this->plays($user),
            BackupSection::Ratings => $this->ratings($user),
            BackupSection::Favorites => $this->favorites($user),
            BackupSection::Statuses => $this->statuses($user),
            BackupSection::Lists => $this->lists($user),
            BackupSection::HiddenEvents => $this->hiddenEvents($user),
        };
    }

    /**
     * The parts of the profile the account changed from where every account
     * starts; the rest restores as it is anyway.
     *
     * @return Generator<int, BackupSetting>
     */
    public function profile(User $user): Generator
    {
        foreach (ProfileField::cases() as $field) {
            $value = $field->of($user);

            if ($value !== null) {
                yield new BackupSetting($field->value, $value);
            }
        }
    }

    /**
     * The settings as stored: a setting no page ever saved is not there and
     * keeps following its default wherever the backup goes; one a page saved
     * is, even at its default, and a restore weighs it against the account.
     *
     * @return Generator<int, BackupSetting>
     */
    public function preferences(User $user): Generator
    {
        foreach ($user->preferences->toStored() as $key => $value) {
            if ($key !== UserPreferences::DETECTED_TIMEZONE) {
                yield new BackupSetting($key, $value);
            }
        }
    }

    /**
     * In the order they happened.
     *
     * @return Generator<int, BackupPlay>
     */
    public function plays(User $user): Generator
    {
        $plays = $user->plays()
            ->with(['mediaItem', 'watchCycle:id,number'])
            ->orderBy('watched_at')
            ->orderBy('id')
            ->lazy(self::CHUNK)->chunk(self::CHUNK);

        foreach ($plays as $page) {
            $ids = $page->where('issues_mapped', true)->pluck('id')->all();
            $linked = [];
            if ($ids !== []) {
                $rows = DB::table('undated_issue_reads')
                    ->join('media_items', 'media_items.id', '=', 'undated_issue_reads.media_item_id')
                    ->where('user_id', $user->id)->whereIntegerInRaw('play_id', $ids)
                    ->orderBy('provider_ref')->get(['play_id', 'provider_ref']);
                foreach ($rows as $row) {
                    $linked[QueryRow::int($row, 'play_id')][] = QueryRow::text($row, 'provider_ref');
                }
            }

            $candidates = [];
            foreach ($page as $play) {
                if (! $play->issues_mapped && $play->watch_cycle_id === null) {
                    $candidates[$play->id] = $play->mediaItem;
                }
            }
            $counters = BackupIssueCounter::forVolumes($user, $candidates);
            $closed = array_filter($counters, fn (BackupIssueCounter $counter): bool => $counter->playId !== null && isset($candidates[$counter->playId]));
            $calculated = [];
            foreach (BackupIssueCounter::positions($user, $closed, self::CHUNK) as $seriesId => $position) {
                $calculated[$seriesId][] = $position->ref;
            }

            foreach ($page as $play) {
                $counter = isset($candidates[$play->id]) ? ($counters[$play->media_item_id] ?? null) : null;
                $earlier = $counter !== null && $counter->playId !== $play->id;
                $refs = $play->issues_mapped ? ($linked[$play->id] ?? []) : null;
                if ($counter !== null) {
                    $refs = $earlier ? [] : ($calculated[$play->media_item_id] ?? []);
                    sort($refs, SORT_STRING);
                }
                yield new BackupPlay(
                    BackupPosition::of($play->mediaItem),
                    CarbonImmutable::instance($play->watched_at),
                    $play->outcome,
                    $play->amount ?? ($earlier ? null : $counter?->count),
                    $play->cycleNumber(),
                    MutationSource::tryFromValue($play->source),
                    $play->date_precision,
                    $refs,
                    $play->pending_issue_refs ?? [],
                    $play->prior_attempt || ($earlier && $play->outcome === PlayOutcome::Dropped),
                );
            }
        }
    }

    /** @return Generator<int, BackupPosition> Reads from open counters are independent of dated history. */
    private function undatedIssueReads(User $user): Generator
    {
        $issues = MediaItem::query()->whereIn('id', DB::table('undated_issue_reads')
            ->where('user_id', $user->id)->whereNull('play_id')->select('media_item_id'));

        foreach ($issues->lazyById(self::CHUNK) as $issue) {
            yield BackupPosition::of($issue);
        }

        $open = $user->mediaStates()->where('progress', '>', 0)
            ->whereHas('mediaItem', fn (Builder $query) => $query->where('type', MediaKind::Comic))
            ->with('mediaItem')->lazyById(self::CHUNK);
        foreach ($open->chunk(self::CHUNK) as $page) {
            $counters = BackupIssueCounter::forVolumes($user, $page->map(fn (MediaUserState $state): MediaItem => $state->mediaItem));
            foreach (BackupIssueCounter::positions($user, $counters, self::CHUNK) as $position) {
                yield $position;
            }
        }

        // A resumed attempt may still be waiting for an issue to return.
        // Only its stable identity is known, even with the module disabled.
        $pending = UndatedIssueReads::pending()
            ->join('media_items as series', 'series.id', '=', 'issue_read_references.media_item_id')
            ->where('user_id', $user->id)->where('series.type', MediaKind::Comic)
            ->orderBy('series.id')->orderBy('issue_read_references.provider_ref')
            ->select(['series.provider', 'series.provider_ref as parent_ref', 'issue_read_references.provider_ref']);
        foreach ($pending->lazy(self::CHUNK) as $row) {
            $ref = QueryRow::text($row, 'provider_ref');
            if (str_starts_with($ref, QueryRow::text($row, 'parent_ref').':')) {
                yield new BackupPosition('issue', QueryRow::text($row, 'provider'), $ref);
            }
        }
    }

    /**
     * @return Generator<int, BackupRating>
     */
    public function ratings(User $user): Generator
    {
        foreach ($user->ratings()->with('mediaItem')->lazyById(self::CHUNK) as $rating) {
            yield new BackupRating(BackupPosition::of($rating->mediaItem), $rating->rating, $this->moment($rating->updated_at));
        }
    }

    /**
     * @return Generator<int, BackupFavorite>
     */
    public function favorites(User $user): Generator
    {
        foreach ($user->favorites()->with('mediaItem')->lazyById(self::CHUNK) as $favorite) {
            yield new BackupFavorite(BackupPosition::of($favorite->mediaItem), $this->moment($favorite->created_at));
        }
    }

    /**
     * @return Generator<int, BackupStatus>
     */
    public function statuses(User $user): Generator
    {
        $states = $user->mediaStates()->with('mediaItem')->lazyById(self::CHUNK);
        foreach ($states->chunk(self::CHUNK) as $page) {
            $counters = BackupIssueCounter::forVolumes($user, $page->map(fn (MediaUserState $state): MediaItem => $state->mediaItem));
            foreach ($page as $state) {
                $mapped = isset($counters[$state->media_item_id]);
                if ($mapped && $state->status === MediaUserStatus::InProgress) {
                    continue;
                }
                yield new BackupStatus(
                    BackupPosition::of($state->mediaItem),
                    $state->status,
                    $this->moment($state->created_at),
                    $mapped ? null : $state->progress,
                    $this->moment($state->updated_at),
                );
            }
        }
    }

    /**
     * In the order the user arranged them: a restore makes them one after
     * another, so the order travels as the order of the entries.
     *
     * @return Generator<int, BackupList>
     */
    public function lists(User $user): Generator
    {
        $lists = $user->lists()
            ->with(['items.mediaItem', 'items.person', 'items.company'])
            ->orderBy('position')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($lists as $list) {
            yield BackupList::of($list);
        }
    }

    /**
     * @return Generator<int, BackupCycle>
     */
    public function cycles(User $user): Generator
    {
        $cycles = WatchCycle::query()
            ->where('user_id', $user->id)
            ->with('mediaItem')
            ->lazyById(self::CHUNK);

        foreach ($cycles as $cycle) {
            yield new BackupCycle(BackupPosition::of($cycle->mediaItem), $cycle->number, CarbonImmutable::instance($cycle->started_at));
        }
    }

    /**
     * The bells the user rang or silenced; an auto-follow a creator rang is
     * left to come back with the creator's bell.
     *
     * @return Generator<int, BackupFollow>
     */
    public function follows(User $user): Generator
    {
        $follows = $user->follows()
            ->where(fn (Builder $own) => $own
                ->where('mode', FollowMode::Mute->value)
                ->orWhere(fn (Builder $unsponsored) => $unsponsored->unsponsored()))
            ->with(['mediaItem', 'person', 'company', 'list'])
            ->lazyById(self::CHUNK);

        foreach ($follows as $follow) {
            yield BackupFollow::of($follow);
        }
    }

    /**
     * @return Generator<int, BackupHiddenEvent>
     */
    public function hiddenEvents(User $user): Generator
    {
        $events = $this->events->hiddenBy($user)->lazyById(self::CHUNK);

        foreach ($events as $event) {
            yield BackupHiddenEvent::of($event);
        }
    }

    private function moment(?DateTimeInterface $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::instance($at);
    }
}
