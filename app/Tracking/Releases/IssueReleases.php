<?php

namespace App\Tracking\Releases;

use App\Accounts\Preferences\NotificationEvent;
use App\Accounts\Preferences\PreferenceKeys;
use App\Catalog\Data\MediaSummary;
use App\Catalog\ItemMetadata;
use App\Catalog\MediaItemSummaries;
use App\Catalog\MediaTypeDefinition;
use App\Enums\PositionStatus;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Support\Numbers;
use App\Tracking\Settings\TypeOption;
use App\Tracking\Surface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** @phpstan-import-type CardExtra from MediaSummary */
final readonly class IssueReleases implements ReleaseSource
{
    public function typeOptions(MediaTypeDefinition $type): array
    {
        return [TypeOption::on(
            key: 'issues',
            label: 'settings.new_issues',
            description: 'settings.an_issue_of_a_tracked_comic',
            phrase: 'settings.phrase_new_issues',
            surfaces: [Surface::Notifications],
            preference: fn (): string => PreferenceKeys::notifies(NotificationEvent::Issues),
        )];
    }

    public function releases(array $rootIds, ReleaseWindow $window): Collection
    {
        // The catalog stores the sale date, falling back to the cover date.
        // A series' own date does not announce an issue.
        $issues = MediaItem::query()
            ->whereIn('parent_id', $rootIds)
            ->whereNull('gone_at')
            ->datedWithin('release_date', $window->from, $window->to)
            ->with('parent')
            ->orderBy('number')->orderBy('id')->get();

        $viewer = $window->viewer->id;
        $settled = $window->surface === Surface::Notifications
            ? self::settled([$viewer], Numbers::ints($issues->modelKeys()))
            : [];
        $entries = [];
        foreach ($issues as $issue) {
            $series = $issue->parent;
            if ($series === null || $series->gone_at !== null || isset($settled[$viewer][$issue->id]) || ItemMetadata::issueNumber($issue) === null) {
                continue;
            }

            $entries[] = self::entry($issue, $series, $window->followedViaOf($series));
        }

        return new Collection($entries);
    }

    /**
     * The morning run and a late discovery both leave out issues the reader
     * has read or skipped in this cycle. The calendar keeps their dates.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $issueIds
     * @return array<int, array<int, true>> user id => issue ids
     */
    public static function settled(array $userIds, array $issueIds): array
    {
        if ($userIds === [] || $issueIds === []) {
            return [];
        }

        $rows = LibraryEntry::query()
            ->whereIntegerInRaw('user_id', $userIds)
            ->whereIntegerInRaw('media_item_id', $issueIds)
            ->where(fn (Builder $query) => $query->where('watched', true)->orWhere('status', PositionStatus::Dropped))
            ->get(['user_id', 'media_item_id']);

        $settled = [];
        foreach ($rows as $row) {
            $settled[$row->user_id][$row->media_item_id] = true;
        }

        return $settled;
    }

    /** @param  CardExtra  $extra */
    public static function entry(MediaItem $issue, MediaItem $series, array $extra = []): ReleaseEntry
    {
        $title = $series->titleIn(MediaItemSummaries::locale());

        return new ReleaseEntry(
            media: MediaItemSummaries::summary($issue, [
                ...$extra,
                'showTitle' => $title,
            ]),
            rootId: $series->id,
            rootType: $series->type,
            showTitle: $title,
            itemId: $issue->id,
        );
    }
}
