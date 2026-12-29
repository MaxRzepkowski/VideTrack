<?php

namespace App\Notifications;

use App\Accounts\Preferences\NotificationEvent;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What a notification is about: always a fact from outside, never a prompt. */
#[TypeScript]
enum MediaEventType: string
{
    case EpisodeAired = 'episode_aired';
    case IssueReleased = 'issue_released';
    case SeasonPremiere = 'season_premiere';
    case Premiere = 'premiere';
    /** A film leaving cinemas for home release. */
    case HomeRelease = 'home_release';
    case DateChanged = 'date_changed';
    /** A title not yet out took a new name. */
    case TitleChanged = 'title_changed';
    /** A show's coming episodes moved to other days or pulled from the schedule. */
    case EpisodesMoved = 'episodes_moved';
    case ShowStatus = 'show_status';
    case SeasonAnnounced = 'season_announced';
    /** A tracked game's DLC, remake or remaster first listed, still to come. */
    case RelatedAnnounced = 'related_announced';
    case PersonNewTitle = 'person_new_title';
    case CompanyNewTitle = 'company_new_title';
    case CollectionNewItem = 'collection_new_item';
    /** Titles of the user's library their source no longer has. */
    case TitlesRemoved = 'titles_removed';
    /** A followed collection its source no longer has. */
    case CollectionRemoved = 'collection_removed';

    /**
     * The switches that let it through, every one of them on; none where
     * nothing silences it — a home release answers to the release mode the
     * feed already applied.
     *
     * @return list<NotificationEvent>
     */
    public function preferences(): array
    {
        return match ($this) {
            self::EpisodeAired, self::SeasonPremiere => [NotificationEvent::Episodes],
            self::IssueReleased => [NotificationEvent::Issues],
            self::Premiere => [NotificationEvent::Premieres],
            self::HomeRelease => [],
            self::DateChanged => [NotificationEvent::DateChanges],
            // A moved episode is a moved date, and news of the show's episodes.
            self::EpisodesMoved => [NotificationEvent::DateChanges, NotificationEvent::Episodes],
            self::TitleChanged => [NotificationEvent::TitleChanges],
            // A new season is news about the show, as its status is.
            self::ShowStatus, self::SeasonAnnounced => [NotificationEvent::ShowStatus],
            self::PersonNewTitle => [NotificationEvent::PersonTitles],
            self::CompanyNewTitle => [NotificationEvent::CompanyTitles],
            self::CollectionNewItem => [NotificationEvent::CollectionItems],
            self::RelatedAnnounced => [NotificationEvent::RelatedAnnounced],
            self::TitlesRemoved, self::CollectionRemoved => [NotificationEvent::Removals],
        };
    }

    /**
     * Whether it opens on a page of its own whatever it lists: news of what
     * went away is read there, with what became of it.
     */
    public function opensOwnPage(): bool
    {
        return in_array($this, [self::TitlesRemoved, self::CollectionRemoved], true);
    }

    /** Whether it announces a title a followed person, company or collection brought in. */
    public function comesFromCreators(): bool
    {
        return in_array($this, [self::PersonNewTitle, self::CompanyNewTitle, self::CollectionNewItem], true);
    }
}
