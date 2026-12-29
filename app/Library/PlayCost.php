<?php

namespace App\Library;

use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProgressUnit;
use App\Enums\PlayOutcome;
use App\Library\Data\EntryCost;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What one history entry cost, in its type's unit: the minutes a viewing
 * took, the pages or hours a reading or a playthrough logged. One rule for
 * every total (the dashboard tiles, the history's day headings), in PHP for
 * a row at hand and in SQL for a sum, side by side so they cannot drift.
 *
 * - A progress type (games, reading) counts what the user logged, whether
 *   the attempt was completed or dropped — never the estimate in `runtime`
 *   (a time to beat).
 * - A viewing counts its logged minutes; without them, a completed one costs
 *   its runtime, and an episode the provider left without one costs what its
 *   title declares an episode costs. A dropped viewing without logged
 *   minutes costs nothing: a runtime would be a guess at what was not watched.
 * - A marked part of a reading series costs one unit per completion. A
 *   series entry only costs its own frozen counter, if it carries one.
 */
final readonly class PlayCost
{
    public function __construct(private MediaTypeRegistry $types) {}

    /** Null when the entry cost nothing countable. */
    public function of(string $type, PlayOutcome $outcome, ?int $amount, ?int $runtime, ?int $titleRuntime): ?EntryCost
    {
        $definition = $this->types->has($type) ? $this->types->get($type) : null;

        if ($definition === null || (! $definition->playable && $definition->progressUnit === null)) {
            return null;
        }

        $unit = $this->partUnit($definition);
        if ($unit !== null) {
            return $outcome === PlayOutcome::Completed ? new EntryCost($unit, 1) : null;
        }

        $cost = match (true) {
            $definition->progressUnit !== null, $outcome !== PlayOutcome::Completed => $amount ?? 0,
            default => $amount ?? $runtime ?? $titleRuntime ?? 0,
        };

        return $cost > 0 ? new EntryCost($definition->progressUnit, $cost) : null;
    }

    /**
     * The same cost as an SQL expression over a play joined with its item
     * and its title (the projection's root), with its bindings.
     *
     * @param  literal-string  $plays
     * @param  literal-string  $items
     * @param  literal-string  $titles
     * @return array{0: literal-string, 1: list<string>}
     */
    public function sql(string $plays = 'plays', string $items = 'media_items', string $titles = 'roots'): array
    {
        $counting = $this->types->playableCodes();
        $parts = array_keys(array_filter($this->types->all(), fn (MediaTypeDefinition $definition): bool => $this->partUnit($definition) !== null));
        $progress = array_keys(array_filter($this->types->all(), fn (MediaTypeDefinition $definition): bool => $definition->progressUnit !== null));

        $logged = "coalesce({$plays}.amount, 0)";
        $viewing = "case when {$plays}.outcome = ? then coalesce({$plays}.amount, {$items}.runtime, {$titles}.runtime, 0) else {$logged} end";

        $sql = "case when {$items}.type in ({$this->placeholders($parts)}) then case when {$plays}.outcome = ? then 1 else 0 end"
            ." when {$items}.type in ({$this->placeholders($progress)}) then {$logged}"
            ." when {$items}.type not in ({$this->placeholders($counting)}) then 0"
            ." else {$viewing} end";

        return [$sql, [...$parts, PlayOutcome::Completed->value, ...$progress, ...$counting, PlayOutcome::Completed->value]];
    }

    private function partUnit(MediaTypeDefinition $definition): ?ProgressUnit
    {
        if (! $definition->playable || $definition->parentType === null) {
            return null;
        }

        $unit = $this->types->get($definition->parentType)->progressUnit;

        return $unit?->isRead() ? $unit : null;
    }

    /**
     * Joins a play (`plays` joined with its item as `media_items`) to the
     * title the library projection files it under, as `roots` — the title
     * sql() prices an entry against when the entry has no runtime of its own.
     */
    public function joinTitles(Builder $query): Builder
    {
        return $query
            ->leftJoin('library_entries', fn (JoinClause $join) => $join
                ->on('library_entries.media_item_id', '=', 'plays.media_item_id')
                ->on('library_entries.user_id', '=', 'plays.user_id'))
            ->leftJoin('media_items as roots', 'roots.id', '=', 'library_entries.root_id');
    }

    /**
     * The same title's runtime as a column of a scan that cannot take the
     * join (a feed shared with other sources), as `title_runtime`.
     */
    public function titleRuntimeColumn(): Expression
    {
        return DB::raw('(select roots.runtime from library_entries join media_items as roots on roots.id = library_entries.root_id'
            .' where library_entries.user_id = plays.user_id and library_entries.media_item_id = plays.media_item_id) as title_runtime');
    }

    /**
     * @param  list<string>  $values
     * @return literal-string
     */
    private function placeholders(array $values): string
    {
        // `in ()` is not SQL; a code no type has stands in for the empty set.
        return $values === [] ? "''" : implode(', ', array_fill(0, count($values), '?'));
    }
}
