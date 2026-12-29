<?php

namespace App\Catalog;

use App\Support\QueryRow;
use Illuminate\Support\Facades\DB;

/** Only a complete, unambiguous reading order can give a counter permanent issue identities. */
final class IssueOrder
{
    /**
     * @param  array<int, int>  $totals  Expected length by series id.
     * @return array<int, int> The subset whose first through last positions are present.
     */
    public static function complete(array $totals): array
    {
        if ($totals === []) {
            return [];
        }

        $orders = DB::table('media_items')->whereIntegerInRaw('parent_id', array_keys($totals))
            ->whereNull('gone_at')->groupBy('parent_id')
            ->havingRaw('min(number) = 1 and max(number) = count(*) and count(distinct number) = count(*) and count(distinct source_id) = count(*)')
            ->selectRaw('parent_id, count(*) as size')->get();

        $confirmed = [];
        foreach ($orders as $row) {
            $id = QueryRow::int($row, 'parent_id');
            if (QueryRow::int($row, 'size') === $totals[$id]) {
                $confirmed[$id] = $totals[$id];
            }
        }

        return $confirmed;
    }
}
