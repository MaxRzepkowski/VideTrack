<?php

namespace App\Catalog;

use App\Support\LikePattern;
use App\Support\Locales;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Grammar;

/**
 * The name on the reader's card, following MediaItem::titleIn(). The query's
 * grammar quotes the JSON paths and the alias at each level of a series.
 */
final readonly class ReaderTitleSql implements Expression
{
    /**
     * @param  literal-string  $clause  SQL with placeholders for the displayed title and the source title
     * @param  literal-string  $table
     */
    private function __construct(private string $locale, private string $clause, private string $table = 'media_items') {}

    /** @param literal-string $table */
    public static function matches(string $locale, string $table = 'media_items', bool $prefix = false): self
    {
        $match = '(title_fold(%s) like title_fold(?) escape ? or title_fold(%s) like title_fold(?) escape ?)';

        return new self($locale, $prefix ? "case when {$match} then 0 else 1 end" : $match, $table);
    }

    /** @return list<string> */
    public static function bindings(string $pattern): array
    {
        return [$pattern, LikePattern::ESCAPE, $pattern, LikePattern::ESCAPE];
    }

    /**
     * A list can mix titles and creator names. Sort the entire result before pagination.
     *
     * @param  Builder<covariant Model>  $query
     * @param  'asc'|'desc'  $direction
     */
    public static function order(Builder $query, string $locale, string $direction = 'asc', bool $creators = false): void
    {
        $key = $creators ? 'title_key(coalesce(%s, people.name, companies.name), ?)' : 'title_key(%s, ?)';
        $query->orderBy(new self($locale, $key), $direction)->addBinding($locale, 'order');
    }

    public function getValue(Grammar $grammar): string
    {
        $column = $this->table.'.localized_titles';
        $source = $grammar->wrap($this->table.'.title');
        $visible = sprintf(
            'coalesce(%s, %s, %s)',
            $grammar->wrap($column.'->'.$this->locale.'->title'),
            $grammar->wrap($column.'->'.Locales::fallback().'->title'),
            $source,
        );

        return sprintf($this->clause, $visible, $source);
    }
}
