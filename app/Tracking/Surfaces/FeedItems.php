<?php

namespace App\Tracking\Surfaces;

use App\Catalog\Data\IssueEntry;
use App\Catalog\EpisodeCode;
use App\Catalog\ImageUrls;
use App\Catalog\RelatedReleaseCard;
use App\Enums\ReleaseKind;
use App\Http\CardPages;
use App\Models\User;
use App\Support\PublicUrl;
use App\Tracking\Releases\ReleaseEntry;

/**
 * What a subscription feed says, the same in the iCal and the RSS feed: its
 * name, and of each release its name, the facts under it in the current
 * locale, the page it leads to and the identifier a subscriber keeps it by.
 */
final readonly class FeedItems
{
    /** How often a subscribed app asks for a feed again. */
    public const REFRESH_MINUTES = 12 * 60;

    public function __construct(private CardPages $pages) {}

    /** What a calendar app or a reader calls the subscription. */
    public function name(User $user): string
    {
        return __('calendar.feed_name', ['app' => config()->string('app.name'), 'name' => $user->username]);
    }

    /** A series part carries its printed number or episode code and its own title, if named. */
    public function title(ReleaseEntry $entry): string
    {
        $media = $entry->media;

        if ($entry->showTitle !== null) {
            $code = $media->issueNumber === null
                ? EpisodeCode::of($media->seasonNumber ?? 0, $media->number ?? 0)
                : IssueEntry::numberedTitle($media->issueNumber);

            $named = ! $entry->isIssue() || ($media->title !== $code && $media->title !== $entry->showTitle);

            return "{$entry->showTitle} {$code}".($named ? " – {$media->title}" : '');
        }

        return $media->title;
    }

    /**
     * What the calendar card says beside the title, one fact per line: what
     * the episode opens or closes, which game a DLC or a remake is of, which
     * release of a film, where, why it is on the calendar, and an episode's
     * synopsis.
     *
     * @return list<string>
     */
    public function facts(ReleaseEntry $entry): array
    {
        $media = $entry->media;
        $note = $media->extra['releaseNote'] ?? null;
        $via = $media->extra['followedVia'] ?? [];

        $facts = [];

        if ($media->episodeBadge !== null) {
            $facts[] = $media->episodeBadge->label();
        }

        // A DLC or a remake: its title alone says neither what it is nor whose.
        $facts = [...$facts, ...RelatedReleaseCard::of($media->extra)?->facts() ?? []];

        if (in_array($media->releaseKind, [ReleaseKind::Home, ReleaseKind::Both], true)) {
            $facts[] = __('common.outside_cinemas');
        }

        foreach ([$media->platform, $media->releaseStatus, $note] as $fact) {
            if ($fact !== null && $fact !== '') {
                $facts[] = $fact;
            }
        }

        if ($via !== []) {
            $facts[] = __('calendar.because_you_follow_name', ['name' => implode(', ', $via)]);
        }

        if ($media->overview !== null && $media->overview !== '') {
            $facts[] = $media->overview;
        }

        return $facts;
    }

    /** The release's own page at the instance's address: the reader opens it from another app. */
    public function url(ReleaseEntry $entry): string
    {
        return PublicUrl::to($this->pages->path($entry->media->type, $entry->media->ref));
    }

    /** The cover a reader shows beside the item: an episode's is its show's poster. */
    public function cover(ReleaseEntry $entry): ?string
    {
        $media = $entry->media;

        return ImageUrls::of($media->extra['showPoster'] ?? $media->posterPath, ImageUrls::POSTER);
    }

    /**
     * Stable per release so re-fetches update rather than duplicate; the
     * platform and the release status keep a game's several releases apart,
     * as the calendar page does. (A film's two releases differ by date; on
     * one day they arrive merged.) A feed's variant never enters it: the same
     * release is the same item in every subscription that carries it. The
     * release's own date, not the viewer's day of it: a slot that moves to
     * the next day in their zone is still the item already handed out.
     */
    public function uid(ReleaseEntry $entry): string
    {
        $media = $entry->media;

        // A renumbered episode keeps its row. A related release with no
        // row has its own provider ref, distinct from its parent game.
        $identity = $entry->itemId === null ? $media->ref : 'item'.$entry->itemId;
        $platforms = $entry->platforms;
        sort($platforms, SORT_STRING);
        $variant = $platforms === [] && $media->releaseStatus === null
            ? ''
            : md5(json_encode([$platforms, $media->releaseStatus], JSON_THROW_ON_ERROR));

        return implode('-', [
            $media->type,
            $identity,
            $variant,
            $media->releaseDate,
        ]).'@videtrack';
    }
}
