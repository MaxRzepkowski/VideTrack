<?php

namespace App\Catalog;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * The climb of {@see Hierarchy} inside one SQL query: a query over
 * `media_items` joins the parent and grandparent of each row, and reads the
 * container of a given type or the root above it from them. A hierarchy is at
 * most three levels deep (show → season → episode), so two joins reach every
 * ancestor; the join aliases and the expressions reading them live here
 * together, so they change together.
 */
final class AncestorSql
{
    public const TABLES = ['media_items', 'parents', 'grandparents'];

    private const PARENTS = 'media_items as parents';

    /**
     * Joins the parent and grandparent of the `media_items` row, as `parents`
     * and `grandparents`. Joined once per query, so callers that each need the
     * ancestors for their own reasons share the join.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function join(Builder $query): void
    {
        $joined = collect($query->getQuery()->joins ?? [])->contains(fn (JoinClause $join): bool => $join->table === self::PARENTS);

        if ($joined) {
            return;
        }

        $query
            ->leftJoin(self::PARENTS, 'parents.id', '=', 'media_items.parent_id')
            ->leftJoin('media_items as grandparents', 'grandparents.id', '=', 'parents.parent_id');
    }

    /**
     * The id of the row's ancestor of the given type: the row itself, its
     * parent or its grandparent, null when none is of that type. Needs
     * {@see join()}.
     *
     * @return array{literal-string, list<string>} the SQL and its bindings
     */
    public static function ancestorId(string $type): array
    {
        $sql = <<<'SQL'
            case
                when media_items.type = ? then media_items.id
                when parents.type = ? then parents.id
                when grandparents.type = ? then grandparents.id
            end
            SQL;

        return [$sql, [$type, $type, $type]];
    }

    /**
     * A column of the row, its parent and its grandparent, row first.
     *
     * @param  'id'|'title'  $column
     * @return non-empty-list<literal-string>
     */
    public static function levels(string $column): array
    {
        return array_map(fn (string $table): string => "{$table}.{$column}", self::TABLES);
    }

    /**
     * A column of the root above the row (the row itself when it has no
     * parent). Needs {@see join()}.
     *
     * @param  'id'|'metadata'  $column
     * @return literal-string
     */
    public static function rootColumn(string $column): string
    {
        return "case when grandparents.id is not null then grandparents.{$column} when parents.id is not null then parents.{$column} else media_items.{$column} end";
    }
}
