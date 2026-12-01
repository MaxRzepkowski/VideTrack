<?php

namespace App\Integrations\Import;

/** A kind of entry an import writes, in the order its report counts them. */
enum ImportedKind: string
{
    case Plays = 'plays';
    case Ratings = 'ratings';
    case Favorites = 'favorites';
    case Statuses = 'statuses';
    case Drops = 'drops';
    case ListItems = 'list_items';
    case Cycles = 'cycles';
    case Follows = 'follows';

    /** What the report calls entries of this kind, lower case, before their count. */
    public function noun(string $locale): string
    {
        return match ($this) {
            self::Plays => __('import.kind_plays', [], $locale),
            self::Ratings => __('import.kind_ratings', [], $locale),
            self::Favorites => __('import.kind_favorites', [], $locale),
            self::Statuses => __('import.kind_statuses', [], $locale),
            self::Drops => __('import.kind_drops', [], $locale),
            self::ListItems => __('import.kind_list_items', [], $locale),
            self::Cycles => __('import.kind_cycles', [], $locale),
            self::Follows => __('import.kind_follows', [], $locale),
        };
    }
}
