<?php

namespace App\Users;

use App\Catalog\AncestorSql;
use App\Catalog\ReaderTitleSql;
use App\Catalog\StoredGenres;
use App\Models\User;
use App\Support\LikePattern;
use App\Users\Data\ActivityFilters;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;

/**
 * The filters of a user view that judge the title a card shows rather than
 * the entry behind it: the title search, the genre and the hide toggles.
 * They read a query joined to `media_items`; the search and the genre also
 * climb to its ancestors, which they join themselves.
 */
final readonly class TitleFilters
{
    /**
     * `$subject` is what the hide toggles look at: the item itself, or an
     * expression naming the container a card rolls up into.
     *
     * @param  Builder<covariant Model>  $query
     * @param  literal-string  $subject
     * @param  list<string>  $subjectBindings
     */
    public function apply(Builder $query, User $user, ActivityFilters $filters, string $subject, array $subjectBindings): void
    {
        if ($filters->genre !== null || $filters->q !== null) {
            AncestorSql::join($query);
        }

        if ($filters->q !== null) {
            $query->where(fn (Builder $sub) => $this->orTitleContains($sub, $filters->q, App::getLocale()));
        }

        if ($filters->genre !== null) {
            $this->withGenre($query, $filters->genre);
        }

        if ($filters->hideRated) {
            $this->withoutRated($query, $user, $subject, $subjectBindings);
        }

        if ($filters->hideListed) {
            $query->whereNotExists(fn (QueryBuilder $sub) => $sub
                ->from('list_items')
                ->join('lists', 'lists.id', '=', 'list_items.list_id')
                ->whereRaw("list_items.media_item_id = {$subject}", $subjectBindings)
                ->where('lists.user_id', $user->id)
                ->whereNull('lists.system_key'));
        }
    }

    /**
     * ORs into the query: the row's title, or an ancestor's, holds the term —
     * an episode is found by its show's name as well as its own. Needs
     * {@see AncestorSql::join()}.
     *
     * @param  Builder<covariant Model>  $query
     */
    public function orTitleContains(Builder $query, string $term, string $locale): void
    {
        $like = LikePattern::containing($term);

        foreach (AncestorSql::TABLES as $table) {
            $query->whereRaw(ReaderTitleSql::matches($locale, $table), ReaderTitleSql::bindings($like), 'or');
        }
    }

    /**
     * Leaves out what the user rated; `$subject` names the item the rating
     * would be on.
     *
     * @param  Builder<covariant Model>  $query
     * @param  literal-string  $subject
     * @param  list<string>  $subjectBindings
     */
    public function withoutRated(Builder $query, User $user, string $subject, array $subjectBindings = []): void
    {
        $query->whereNotExists(fn (QueryBuilder $sub) => $sub
            ->from('ratings as hidden_ratings')
            ->whereRaw("hidden_ratings.media_item_id = {$subject}", $subjectBindings)
            ->where('hidden_ratings.user_id', $user->id));
    }

    /**
     * Only rows whose title carries the genre. Genres live in the ROOT item's
     * metadata (episode → season → show). Needs {@see AncestorSql::join()}.
     *
     * @param  Builder<covariant Model>  $query
     */
    public function withGenre(Builder $query, string $genre): void
    {
        $root = AncestorSql::rootColumn('metadata');

        $query->whereRaw('exists (select 1 from '.StoredGenres::entries($root).' as genre_entry where genre_entry.value = ?)', [$genre]);
    }
}
