<?php

namespace App\Library;

use App\Models\MediaList;
use App\Support\LikePattern;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * The title a list shows: its own, or for the Backlog, which has none, a
 * name in the reader's language. Searching lists by title finds the Backlog
 * by that name too.
 */
final class ListTitles
{
    public static function shown(MediaList $list): string
    {
        if ($list->system_key === MediaList::SYSTEM_WATCHLIST) {
            return __('common.backlog');
        }

        return $list->title ?? throw new LogicException('Only the watchlist goes without a title.');
    }

    /**
     * Narrows to lists whose shown title holds the typed term. It adds an
     * `or`, so call it inside a group of its own (`where(fn …)`).
     *
     * @param  Builder<MediaList>  $query
     */
    public static function matching(Builder $query, string $term): void
    {
        $query->whereRaw('title_fold(title) like title_fold(?) escape ?', [LikePattern::containing($term), LikePattern::ESCAPE])
            ->when(str_contains(LikePattern::fold(__('common.backlog')), LikePattern::fold($term)), fn (Builder $backlog) => $backlog->orWhere('system_key', MediaList::SYSTEM_WATCHLIST));
    }
}
