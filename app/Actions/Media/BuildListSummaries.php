<?php

namespace App\Actions\Media;

use App\Library\Data\ListOverview;
use App\Library\ListTitles;
use App\Models\ListItem;
use App\Models\MediaList;
use App\Models\User;
use App\Users\PanelReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\App;
use LogicException;

/**
 * Card summaries of a user's lists (cover collage = first poster paths),
 * system lists first. Private lists are only included for the owner's own
 * view.
 */
final readonly class BuildListSummaries
{
    /** How many covers a list's collage is made of. */
    private const COLLAGE_COVERS = 4;

    /** Leading items looked at for those covers: slack for the ones without a picture, never the whole list. */
    private const COLLAGE_CANDIDATES = 12;

    /**
     * @return list<ListOverview>
     */
    public function execute(User $owner, PanelReader $reader): array
    {
        return array_values($owner->lists()
            ->when($reader === PanelReader::Visitor, fn (Builder $query) => $query->where('is_public', true))
            ->withCount('items')
            ->with(['items' => fn (Relation $query) => $query->with(['mediaItem', 'person', 'company'])->limit(self::COLLAGE_CANDIDATES)])
            ->inManualOrder()
            ->get()
            ->map(fn (MediaList $list) => new ListOverview(
                id: $list->id,
                title: $list->title,
                systemKey: $list->system_key,
                displayTitle: ListTitles::shown($list),
                isPublic: $list->is_public,
                itemCount: $list->items_count ?? throw new LogicException('The lists are counted by withCount above.'),
                createdAt: $list->created_at?->toIso8601String(),
                // Company logos are drawn for a light background, so the collage
                // flags them to render contained on white; posters / portraits
                // stay cover-cropped.
                posterPaths: array_values($list->items
                    ->map(fn (ListItem $item) => match (true) {
                        $item->mediaItem !== null => self::cover($item->mediaItem->posterIn(App::getLocale()), logo: false),
                        $item->person !== null => self::cover($item->person->profile_path, logo: false),
                        $item->company !== null => self::cover($item->company->logo_path, logo: true),
                        default => null,
                    })
                    ->filter()
                    ->take(self::COLLAGE_COVERS)
                    ->all()),
            ))
            ->all());
    }

    /** @return array{path: string, logo: bool}|null */
    private static function cover(?string $path, bool $logo): ?array
    {
        return $path === null ? null : ['path' => $path, 'logo' => $logo];
    }
}
