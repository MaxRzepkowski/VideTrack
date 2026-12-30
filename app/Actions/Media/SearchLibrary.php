<?php

namespace App\Actions\Media;

use App\Catalog\Data\MediaSummary;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ReaderTitleSql;
use App\Library\LibraryHolders;
use App\Models\MediaItem;
use App\Models\User;
use App\Support\LikePattern;
use Illuminate\Support\Facades\App;

/**
 * Title search over what the user already tracks — the command palette's index.
 * Deliberately NOT a provider search: the palette
 * is "jump to something of mine", answered from SQLite in one query, so it
 * responds on the first letter instead of waiting on a network round trip.
 * Finding something new stays the search page's job.
 *
 * "Mine" is any link between the user and a persisted item, as
 * {@see LibraryHolders} counts them, climbed to the title it belongs to —
 * watching a show writes plays on its episodes, not on the show. `media_items` rows are
 * shared by the whole instance, so that scoping is also what keeps one
 * account's titles out of another's palette.
 */
final readonly class SearchLibrary
{
    public function __construct(private LibraryHolders $holders, private MediaTypeRegistry $types) {}

    /**
     * @return list<MediaSummary>
     */
    public function execute(User $user, string $query, int $limit): array
    {
        $term = trim($query);

        if ($term === '') {
            return [];
        }

        $containing = LikePattern::containing($term);
        $locale = App::getLocale();

        $matches = MediaItem::query()
            ->whereIn('id', $this->holders->rootsHeldBy($user->id))
            ->whereIn('type', array_keys($this->types->all()))
            ->whereRaw(ReaderTitleSql::matches($locale), ReaderTitleSql::bindings($containing))
            // A prefix in either name takes precedence over a match in the middle.
            ->orderBy(ReaderTitleSql::matches($locale, prefix: true))
            ->addBinding(ReaderTitleSql::bindings(LikePattern::startingWith($term)), 'order');

        ReaderTitleSql::order($matches, $locale);

        return array_values($matches->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (MediaItem $item): MediaSummary => MediaItemSummaries::summary($item))
            ->all());
    }
}
