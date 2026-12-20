<?php

use App\Actions\Media\SendMediaNotification;
use App\Catalog\Data\RelatedRelease;
use App\Catalog\DatePrecision;
use App\Catalog\GameKind;
use App\Catalog\MediaItemSummaries;
use App\Catalog\TitleStatus;
use App\Models\MediaItem;
use App\Models\NotificationMemory;
use App\Models\User;
use App\Notifications\Events\DateChanged;
use App\Notifications\Events\Released;
use App\Notifications\Events\SeasonAnnounced;
use App\Notifications\Events\ShowStatus;
use App\Notifications\Events\TitleChanged;
use App\Notifications\MediaEventPayload;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tracking\Releases\ReleaseEntry;

function tell(User $user, MediaEventPayload $event): bool
{
    return app(SendMediaNotification::class)->execute($user, $event);
}

/** The film's date moved from `$from` to `$to`, as a refresh reports it. */
function dateMoved(MediaItem $film, ?string $from, string $to): MediaEventPayload
{
    $film->update(['release_date' => $to]);

    return DateChanged::of($film, $from, DatePrecision::Day);
}

test('a date moved back to one said before is news again, each step of the way', function () {
    $user = User::factory()->create();
    $film = MediaItem::factory()->movie()->create(['release_date' => '2027-03-01']);

    $said = [
        tell($user, dateMoved($film, '2027-03-01', '2027-05-01')),
        tell($user, dateMoved($film, '2027-05-01', '2027-03-01')),
        tell($user, dateMoved($film, '2027-03-01', '2027-05-01')),
        // A catch-up run the same day finds the same move: nothing new.
        tell($user, dateMoved($film, '2027-03-01', '2027-05-01')),
    ];

    expect($said)->toBe([true, true, true, false])
        ->and($user->notifications()->count())->toBe(3);
});

test('a status changing back and forth is news at every change, and a show back with a season can end again', function () {
    $user = User::factory()->create();
    $show = MediaItem::factory()->show()->create();
    $running = TitleStatus::ReturningSeries->value;
    $ended = TitleStatus::Ended->value;

    expect(tell($user, ShowStatus::of($show, $ended, $running)))->toBeTrue()
        ->and(tell($user, ShowStatus::of($show, $running, $ended)))->toBeTrue()
        ->and(tell($user, ShowStatus::of($show, $ended, $running)))->toBeTrue()
        ->and(tell($user, ShowStatus::of($show, $ended, $running)))->toBeFalse();

    // It comes back with a new season, which says the news on its own…
    expect(tell($user, SeasonAnnounced::of($show, 3, cameBackAs: TitleStatus::ReturningSeries)))->toBeTrue()
        // …so ending once more is a change, not the ending already said.
        ->and(tell($user, ShowStatus::of($show, $ended, $running)))->toBeTrue()
        ->and($user->notifications()->count())->toBe(5);
});

test('a title renamed and renamed back tells each name once, for good', function () {
    $user = User::factory()->create();
    $film = MediaItem::factory()->movie()->create(['title' => 'Untitled Project']);
    $renamed = function (string $from, string $to) use ($film): MediaEventPayload {
        $film->update(['title' => $to]);

        return TitleChanged::of($film, $from);
    };

    expect(tell($user, $renamed('Untitled Project', 'Dune')))->toBeTrue()
        ->and(tell($user, $renamed('Dune', 'Untitled Project')))->toBeTrue()
        ->and(tell($user, $renamed('Untitled Project', 'Dune')))->toBeFalse();
});

test("a game's DLC tracked on its own hears of a move once, whichever is refreshed first and on whichever day", function () {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $dlc = MediaItem::factory()->game()->create(['provider_ref' => '5000', 'release_date' => '2027-12-31']);

    expect(tell($user, DateChanged::ofRelated($game, new RelatedRelease('5000', 'The Master Trials', GameKind::Dlc, null, '2027-12-31', DatePrecision::Day), '2027-06-30', DatePrecision::Day)))->toBeTrue();

    $this->travel(1)->days();

    expect(tell($user, DateChanged::of($dlc, '2027-06-30', DatePrecision::Day)))->toBeFalse()
        ->and($user->notifications()->count())->toBe(1);
});

test("the inbox's clean-up leaves what was said: the same move does not come back", function () {
    $user = User::factory()->create();
    $film = MediaItem::factory()->movie()->create(['release_date' => '2027-03-01']);
    tell($user, dateMoved($film, '2027-03-01', '2027-05-01'));

    $this->travel(config()->integer('tracker.retention.notifications_days') + 1)->days();
    app(MaintenanceChecks::class)->perform('run-of-alex', [ExpiredDataCleanup::CODE]);

    expect($user->notifications()->count())->toBe(0)
        ->and(tell($user, dateMoved($film, '2027-03-01', '2027-05-01')))->toBeFalse();
});

test("a day's release is remembered as long as the inbox keeps it, a rename for good", function () {
    $user = User::factory()->create();
    $film = MediaItem::factory()->movie()->create(['title' => 'Untitled Project', 'release_date' => today()->toDateString()]);
    tell($user, Released::of(new ReleaseEntry(MediaItemSummaries::summary($film), rootId: $film->id, rootType: 'movie'), today()->toDateString()));
    $film->update(['title' => 'Dune']);
    tell($user, TitleChanged::of($film, 'Untitled Project'));

    $this->travel(config()->integer('tracker.retention.notifications_days') + 1)->days();
    app(MaintenanceChecks::class)->perform('run-of-alex', [ExpiredDataCleanup::CODE]);

    expect(NotificationMemory::query()->where('user_id', $user->id)->pluck('key')->all())->toBe([TitleChanged::of($film, 'Untitled Project')->key]);
});

test('what a season settles holds even when the season itself was said before', function () {
    $user = User::factory()->create();
    $show = MediaItem::factory()->show()->create();
    tell($user, ShowStatus::of($show, TitleStatus::Ended->value, TitleStatus::ReturningSeries->value));
    tell($user, SeasonAnnounced::of($show, 3));

    // Season 3 delisted and listed again as the show returns: not news, but the status is running again.
    expect(tell($user, SeasonAnnounced::of($show, 3, cameBackAs: TitleStatus::ReturningSeries)))->toBeFalse()
        ->and(tell($user, ShowStatus::of($show, TitleStatus::Ended->value, TitleStatus::ReturningSeries->value)))->toBeTrue();
});
