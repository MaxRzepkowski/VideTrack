<?php

namespace App\Catalog;

use App\Models\MediaItem;
use App\Support\Payload;
use App\Support\QueryRow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * An import, a first reading or a favourite can discover an issue before
 * the daily refresh. Remember the references with the catalog transaction,
 * then acknowledge them after delivery. No per-reader data lives here.
 */
final class IssueReleaseChecks
{
    /** Preserve the first known length through any number of count-only responses. */
    public static function beforeCountChange(MediaItem $comic, ?int $length): void
    {
        if ($length !== null) {
            self::row($comic)->insertOrIgnore(['media_item_id' => $comic->id, 'previous_length' => $length, 'pending' => '[]']);
        }
    }

    /**
     * @param  list<string>  $order  Incoming full references.
     * @param  list<string>  $stored  Include retired parts so a return or renumbering is not new.
     * @return list<string>
     */
    public static function pending(MediaItem $comic, array $order, array $stored, ?int $length): array
    {
        $row = self::row($comic)->first();
        $waiting = $row === null ? [] : self::waiting($row);
        if ($stored === []) {
            // A legacy counter names the first N issues. With no previous
            // count the first complete answer establishes the baseline.
            $first = $row === null ? $length : QueryRow::intOrNull($row, 'previous_length') ?? $length;

            return $first === null ? [] : array_slice($order, $first);
        }

        // An announced issue may disappear for its release day. Keep it
        // eligible for its first delivery when the provider lists it again.
        return [...$waiting, ...array_values(array_diff($order, $stored, $waiting))];
    }

    /**
     * Only the day's listed issues present before the morning run can be
     * acknowledged after it. A concurrent arrival is still owed a check.
     *
     * @param  list<string>|null  $types
     * @return array<int, list<string>>
     */
    public static function dueOn(string $day, ?array $types = null): array
    {
        if ($types === []) {
            return [];
        }

        $parts = MediaItem::query();
        if ($types !== null) {
            $parts->whereIn('type', $types);
        }
        $due = $parts->whereIn('parent_id', DB::table('issue_release_checks')->select('media_item_id')->whereNull('previous_length'))
            ->whereNull('gone_at')->whereHas('parent', fn ($query) => $query->whereNull('gone_at'))
            ->datedWithin('release_date', $day, $day)->get(['parent_id', 'provider_ref']);
        $grouped = [];
        foreach ($due as $issue) {
            if ($issue->parent_id !== null) {
                $grouped[$issue->parent_id][] = $issue->provider_ref;
            }
        }

        return $grouped;
    }

    /** @param array<int, list<string>> $confirmed A concurrent refresh may already have discovered more. */
    public static function confirmed(array $confirmed, ?string $day = null): void
    {
        if ($confirmed === []) {
            return;
        }

        DB::transaction(function () use ($confirmed, $day): void {
            // If a listing changed during the morning run, some readers
            // may not have seen it. Keep it pending until a full delivery.
            $listed = $day === null ? $confirmed : self::dueOn($day);
            $rows = DB::table('issue_release_checks')->whereIntegerInRaw('media_item_id', array_keys($confirmed))
                ->whereNull('previous_length')->lockForUpdate()->get();
            $remaining = [];
            foreach ($rows as $row) {
                $id = QueryRow::int($row, 'media_item_id');
                $delivered = array_intersect($confirmed[$id], $listed[$id] ?? []);
                if ($delivered !== []) {
                    $remaining[$id] = array_values(array_diff(self::waiting($row), $delivered));
                }
            }
            self::remember($remaining);
        });
    }

    /** @param array<int, list<string>> $bySeries */
    public static function remember(array $bySeries): void
    {
        $done = $pending = [];
        foreach ($bySeries as $id => $refs) {
            if ($refs === []) {
                $done[] = $id;
            } else {
                $pending[] = ['media_item_id' => $id, 'previous_length' => null, 'pending' => json_encode($refs, JSON_THROW_ON_ERROR)];
            }
        }
        if ($done !== []) {
            DB::table('issue_release_checks')->whereIntegerInRaw('media_item_id', $done)->delete();
        }
        if ($pending !== []) {
            DB::table('issue_release_checks')->upsert($pending, ['media_item_id']);
        }
    }

    /** @return list<string> */
    private static function waiting(stdClass $row): array
    {
        return Payload::strings(json_decode(QueryRow::text($row, 'pending'), true, flags: JSON_THROW_ON_ERROR));
    }

    private static function row(MediaItem $comic): Builder
    {
        return DB::table('issue_release_checks')->where('media_item_id', $comic->id);
    }
}
