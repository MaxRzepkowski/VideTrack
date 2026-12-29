<?php

namespace App\Integrations\VideTrack\Backup;

use App\Catalog\MediaKind;
use App\Catalog\ProgressTotals;
use App\Catalog\ProgressUnit;
use App\Library\UndatedIssueReads;
use App\Models\MediaItem;
use App\Models\User;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Read the identities a legacy counter represents before they are stored.
 * A backup must survive another reading order without changing the library.
 */
final readonly class BackupIssueCounter
{
    private function __construct(public ?int $playId, public int $count) {}

    /**
     * Only the complete local order can replace a counter. The module may
     * have been switched off since the order was saved.
     *
     * @param  iterable<MediaItem>  $volumes
     * @return array<int, self> keyed by series id
     */
    public static function forVolumes(User $user, iterable $volumes): array
    {
        $totals = [];
        foreach ($volumes as $volume) {
            if ($volume->type === MediaKind::Comic->value) {
                $total = ProgressTotals::forUnit($volume, ProgressUnit::Issues);
                if ($total !== null) {
                    $totals[$volume->id] = $total;
                }
            }
        }

        $result = [];
        foreach (UndatedIssueReads::confirmed($user, $totals) as $id => $prefix) {
            $result[$id] = new self($prefix['play']?->id, $prefix['count']);
        }

        return $result;
    }

    /**
     * The order selects the first N. Exclude issues already owned by another
     * attempt only afterwards, so no later issue can take their place.
     *
     * @param  array<int, self>  $counters
     * @return Generator<int, BackupPosition> keyed by series id
     */
    public static function positions(User $user, array $counters, int $chunk): Generator
    {
        if ($counters === []) {
            return;
        }

        $known = DB::table('undated_issue_reads')->where('user_id', $user->id)->select('media_item_id');
        $issues = MediaItem::query()->whereIn('parent_id', array_keys($counters))->where('type', 'issue')
            ->whereNull('gone_at')->whereNotIn('id', $known)
            ->select(['id', 'parent_id', 'type', 'number', 'provider', 'provider_ref', 'source_id', 'title']);
        foreach ($issues->lazyById($chunk) as $issue) {
            if ($issue->parent_id !== null && $issue->number <= $counters[$issue->parent_id]->count) {
                yield $issue->parent_id => BackupPosition::of($issue);
            }
        }
    }
}
