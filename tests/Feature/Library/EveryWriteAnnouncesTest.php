<?php

use App\Actions\Library\AddTitlesToList;
use App\Actions\Library\AddToList;
use App\Actions\Library\BackCreatorTitles;
use App\Actions\Library\BackfillCreatorFollow;
use App\Actions\Library\BackfillCycle;
use App\Actions\Library\BackfillDrop;
use App\Actions\Library\BackfillFollow;
use App\Actions\Library\BackfillIssueReads;
use App\Actions\Library\BackfillPlay;
use App\Actions\Library\BackfillRating;
use App\Actions\Library\BackfillStatus;
use App\Actions\Library\CancelRewatch;
use App\Actions\Library\CaptureIssueReads;
use App\Actions\Library\ClearUserData;
use App\Actions\Library\CreateList;
use App\Actions\Library\DeleteList;
use App\Actions\Library\DeletePlay;
use App\Actions\Library\DiscardAttempt;
use App\Actions\Library\DropAttempt;
use App\Actions\Library\DuplicateList;
use App\Actions\Library\LogProgress;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\MoveListItem;
use App\Actions\Library\MovePartHistory;
use App\Actions\Library\RateItem;
use App\Actions\Library\RememberUndoneDrops;
use App\Actions\Library\RemoveListItem;
use App\Actions\Library\RemoveRating;
use App\Actions\Library\ReorderListItems;
use App\Actions\Library\ReorderLists;
use App\Actions\Library\ResumeAttempt;
use App\Actions\Library\SetCreatorFollow;
use App\Actions\Library\SetFavorite;
use App\Actions\Library\SetFollow;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Library\StartOver;
use App\Actions\Library\StartRewatch;
use App\Actions\Library\SyncCreatorLists;
use App\Actions\Library\SyncListMembership;
use App\Actions\Library\UndoDrop;
use App\Actions\Library\UnmarkWatched;
use App\Actions\Library\UpdateList;
use App\Actions\Library\UpdatePlay;
use App\Actions\Library\WithdrawCreatorBacking;
use App\Catalog\Creators\CreatorKind;
use App\Catalog\Creators\CreatorRef;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Library\BackfillBatch;
use App\Library\Data\IssueReadMapping;
use App\Library\Data\ListTarget;
use App\Library\Data\PlayCorrection;
use App\Library\Events\CreatorBackingWithdrawn;
use App\Library\Events\CreatorTitlesBacked;
use App\Library\Events\DropsUndone;
use App\Library\Events\FavoriteSet;
use App\Library\Events\FollowChanged;
use App\Library\Events\IssueReadsRestored;
use App\Library\Events\LibraryCleared;
use App\Library\Events\ListCreated;
use App\Library\Events\ListDeleted;
use App\Library\Events\ListItemAdded;
use App\Library\Events\ListItemRemoved;
use App\Library\Events\ListItemsReordered;
use App\Library\Events\ListsReordered;
use App\Library\Events\ListUpdated;
use App\Library\Events\MediaStatusChanged;
use App\Library\Events\PartHistoryMoved;
use App\Library\Events\PlayAmountChanged;
use App\Library\Events\PlayRecorded;
use App\Library\Events\PlayRemoved;
use App\Library\Events\ProgressLogged;
use App\Library\Events\RatingChanged;
use App\Library\Events\RatingRemoved;
use App\Library\Events\RewatchCancelled;
use App\Library\Events\RewatchStarted;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\MediaUserState;
use App\Models\Person;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Every change to the library is announced — the projection and any outgoing
 * channel can trust the events because no write path is silent. A new action
 * in app/Actions/Library has to bring its scenario here. A scenario that needs
 * a library to act on prepares it apart, before the events are watched, so
 * what the preparation announces cannot pass for the write's own event.
 *
 * @return array<class-string, array{0: class-string, 1: Closure}|array{0: class-string, 1: Closure(User): mixed, 2: Closure}>
 */
function libraryWrites(): array
{
    $at = CarbonImmutable::parse('2026-03-01 20:00');
    $watched = function (User $user) use ($at): MediaItem {
        $movie = MediaItem::factory()->movie()->create();
        app(MarkWatched::class)->execute($user, $movie, WatchedAt::at($at));

        return $movie;
    };
    $rewatching = function (User $user) use ($at): MediaItem {
        $show = makeShowTree([1 => ['2020-01-01']]);
        app(MarkWatched::class)->execute($user, $show, WatchedAt::at($at));
        app(StartRewatch::class)->execute($user, $show);

        return $show;
    };
    $person = fn (): CreatorRef => new CreatorRef(CreatorKind::Person, 'tmdb', Person::factory()->create()->provider_ref);
    $listed = function (User $user) use ($watched): MediaList {
        $list = app(CreateList::class)->execute($user, 'Original');
        app(SyncListMembership::class)->execute($user, $watched($user), [$list->id]);

        return $list->refresh();
    };

    return [
        AddTitlesToList::class => [ListItemAdded::class, fn (User $user) => app(AddTitlesToList::class)->execute($user, $user->watchlist(), [['type' => 'movie', 'ref' => MediaItem::factory()->movie()->create()->provider_ref]], 'en')],
        AddToList::class => [ListItemAdded::class, fn (User $user) => app(AddToList::class)->execute($user, $user->watchlist(), ListTarget::item(MediaItem::factory()->movie()->create()->id))],
        BackCreatorTitles::class => [CreatorTitlesBacked::class, fn (User $user) => app(BackCreatorTitles::class)->execute($user, CreatorKind::Person, Person::factory()->create()->id, [MediaItem::factory()->movie()->create()->id])],
        BackfillCreatorFollow::class => [FollowChanged::class, fn (User $user) => app(BackfillCreatorFollow::class)->execute($user, $person(), 'Bryan Cranston', FollowMode::Follow, 'en')],
        BackfillCycle::class => [RewatchStarted::class, fn (User $user) => app(BackfillCycle::class)->execute($user, makeShowTree([1 => ['2020-01-01']]), 2, $at)],
        BackfillFollow::class => [FollowChanged::class, fn (User $user) => app(BackfillFollow::class)->execute($user, MediaItem::factory()->movie()->create(), FollowMode::Mute)],
        BackfillIssueReads::class => [IssueReadsRestored::class, function (User $user): void {
            $comic = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 1]]);
            $issue = MediaItem::factory()->create(['type' => 'issue', 'provider' => $comic->provider, 'provider_ref' => $comic->provider_ref.':99', 'parent_id' => $comic->id]);
            app(BackfillIssueReads::class)->execute($user, $comic, new IssueReadMapping([$issue]));
        }],
        BackfillDrop::class => [PlayRecorded::class, fn (User $user) => app(BackfillDrop::class)->execute($user, MediaItem::factory()->movie()->create(), $at, BackfillBatch::begin($user))],
        BackfillPlay::class => [PlayRecorded::class, fn (User $user) => app(BackfillPlay::class)->execute($user, MediaItem::factory()->movie()->create(), $at)],
        BackfillRating::class => [RatingChanged::class, fn (User $user) => app(BackfillRating::class)->execute($user, MediaItem::factory()->movie()->create(), 7, $at)],
        BackfillStatus::class => [MediaStatusChanged::class, fn (User $user) => app(BackfillStatus::class)->execute($user, MediaItem::factory()->game()->create(), MediaUserStatus::OnHold, BackfillBatch::begin($user), $at)],
        CaptureIssueReads::class => [IssueReadsRestored::class, function (User $user): void {
            $comic = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 1]]);
            MediaItem::factory()->create(['type' => 'issue', 'provider' => $comic->provider, 'provider_ref' => $comic->provider_ref.':99', 'source_id' => '99', 'number' => 1, 'parent_id' => $comic->id]);
            MediaUserState::factory()->create(['user_id' => $user->id, 'media_item_id' => $comic->id, 'progress' => 1]);
            app(CaptureIssueReads::class)->execute($user, $comic);
        }],
        CancelRewatch::class => [RewatchCancelled::class, $rewatching, fn (User $user, MediaItem $show) => app(CancelRewatch::class)->execute($user, $show)],
        ClearUserData::class => [LibraryCleared::class, fn (User $user) => app(ClearUserData::class)->execute($user)],
        CreateList::class => [ListCreated::class, fn (User $user) => app(CreateList::class)->execute($user, 'Best of')],
        DeleteList::class => [ListDeleted::class, fn (User $user) => app(CreateList::class)->execute($user, 'Gone'), fn (User $user, MediaList $list) => app(DeleteList::class)->execute($user, $list)],
        DeletePlay::class => [PlayRemoved::class, $watched, fn (User $user) => app(DeletePlay::class)->execute($user, Play::query()->firstOrFail())],
        DropAttempt::class => [PlayRecorded::class, fn (User $user) => app(DropAttempt::class)->execute($user, MediaItem::factory()->movie()->create(), WatchedAt::at($at))],
        DiscardAttempt::class => [MediaStatusChanged::class, function (User $user): MediaItem {
            $game = MediaItem::factory()->game()->create();
            app(LogProgress::class)->execute($user, $game, 90, null);

            return $game;
        }, fn (User $user, MediaItem $game) => app(DiscardAttempt::class)->execute($user, $game)],
        DuplicateList::class => [ListItemAdded::class, $listed, fn (User $user, MediaList $list) => app(DuplicateList::class)->execute($user, $list)],
        LogProgress::class => [ProgressLogged::class, fn (User $user) => app(LogProgress::class)->execute($user, MediaItem::factory()->book()->create(), 20, null)],
        MarkWatched::class => [PlayRecorded::class, fn (User $user) => $watched($user)],
        MoveListItem::class => [ListItemsReordered::class, $listed, fn (User $user, MediaList $list) => app(MoveListItem::class)->execute($list, $list->items()->firstOrFail(), 1)],
        MovePartHistory::class => [PartHistoryMoved::class, function (User $user): array {
            $show = makeShowTree([1 => ['2020-01-01', '2020-01-02']]);
            $from = episodeOf($show, 1, 1);
            app(MarkWatched::class)->execute($user, $from, WatchedAt::releaseDate());
            $from->update(['gone_at' => now(), 'provider_ref' => 'archived-'.$from->id]);
            $to = episodeOf($show, 1, 2);

            return [$from, $to->id, $to->provider_ref];
        }, fn (User $user, array $move) => app(MovePartHistory::class)->execute($user, ...$move)],
        RememberUndoneDrops::class => [DropsUndone::class, function (User $user): Play {
            $drop = Play::factory()->for($user)->dropped()->create(['source' => 'ui']);
            projectLibrary($user);

            return $drop;
        },
            fn (User $user, Play $drop) => app(RememberUndoneDrops::class)->execute($user, [$drop])],
        RateItem::class => [RatingChanged::class, fn (User $user) => app(RateItem::class)->execute($user, MediaItem::factory()->movie()->create(), 8)],
        RemoveListItem::class => [ListItemRemoved::class, $listed, fn (User $user, MediaList $list) => app(RemoveListItem::class)->execute($list, $list->items()->firstOrFail())],
        RemoveRating::class => [RatingRemoved::class, function (User $user): MediaItem {
            $movie = MediaItem::factory()->movie()->create();
            app(RateItem::class)->execute($user, $movie, 8);

            return $movie;
        }, fn (User $user, MediaItem $movie) => app(RemoveRating::class)->execute($user, $movie)],
        ReorderListItems::class => [ListItemsReordered::class, fn (User $user) => app(CreateList::class)->execute($user, 'Ordered'), fn (User $user, MediaList $list) => app(ReorderListItems::class)->execute($list, [])],
        ReorderLists::class => [ListsReordered::class, fn (User $user) => app(ReorderLists::class)->execute($user, [])],
        ResumeAttempt::class => [MediaStatusChanged::class, function (User $user): MediaItem {
            $game = MediaItem::factory()->game()->create();
            app(SetMediaStatus::class)->execute($user, $game, MediaUserStatus::OnHold);

            return $game;
        }, fn (User $user, MediaItem $game) => app(ResumeAttempt::class)->execute($user, $game)],
        SetCreatorFollow::class => [FollowChanged::class, fn (User $user) => app(SetCreatorFollow::class)->execute($user, $person(), FollowMode::Follow, 'en')],
        SetFavorite::class => [FavoriteSet::class, fn (User $user) => app(SetFavorite::class)->execute($user, MediaItem::factory()->movie()->create(), true)],
        SetFollow::class => [FollowChanged::class, fn (User $user) => app(SetFollow::class)->execute($user, MediaItem::factory()->movie()->create(), FollowMode::Follow)],
        SetMediaStatus::class => [MediaStatusChanged::class, fn (User $user) => app(SetMediaStatus::class)->execute($user, MediaItem::factory()->game()->create(), MediaUserStatus::OnHold)],
        StartOver::class => [MediaStatusChanged::class, function (User $user) use ($at): MediaItem {
            $game = MediaItem::factory()->game()->create();
            app(DropAttempt::class)->execute($user, $game, WatchedAt::at($at), 120);

            return $game;
        }, fn (User $user, MediaItem $game) => app(StartOver::class)->execute($user, $game, null, WatchedAt::now())],
        StartRewatch::class => [RewatchStarted::class, fn (User $user) => $rewatching($user)],
        SyncCreatorLists::class => [ListItemAdded::class, fn (User $user) => app(SyncCreatorLists::class)->execute($user, $person(), [app(CreateList::class)->execute($user, 'People')->id], 'en')],
        SyncListMembership::class => [ListItemAdded::class, fn (User $user) => app(SyncListMembership::class)->execute($user, MediaItem::factory()->movie()->create(), [$user->watchlist()->id])],
        UndoDrop::class => [PlayRemoved::class, function (User $user) use ($at): MediaItem {
            $movie = MediaItem::factory()->movie()->create();
            app(DropAttempt::class)->execute($user, $movie, WatchedAt::at($at));

            return $movie;
        }, fn (User $user, MediaItem $movie) => app(UndoDrop::class)->execute($user, $movie)],
        UnmarkWatched::class => [PlayRemoved::class, $watched, fn (User $user, MediaItem $movie) => app(UnmarkWatched::class)->execute($user, $movie)],
        UpdateList::class => [ListUpdated::class, fn (User $user) => app(CreateList::class)->execute($user, 'Old name'), fn (User $user, MediaList $list) => app(UpdateList::class)->execute($list, 'New name', null, false)],
        UpdatePlay::class => [PlayAmountChanged::class, function (User $user) use ($at): Play {
            app(MarkWatched::class)->execute($user, MediaItem::factory()->game()->create(), WatchedAt::at($at), 600);

            return Play::query()->firstOrFail();
        }, fn (User $user, Play $play) => app(UpdatePlay::class)->execute($user, $play, PlayCorrection::amount(900))],
        WithdrawCreatorBacking::class => [CreatorBackingWithdrawn::class, function (User $user): Person {
            $person = Person::factory()->create();
            app(BackCreatorTitles::class)->execute($user, CreatorKind::Person, $person->id, [MediaItem::factory()->movie()->create()->id]);

            return $person;
        }, fn (User $user, Person $person) => app(WithdrawCreatorBacking::class)->execute(CreatorKind::Person, $person->id, $user)],
    ];
}

test('every action that writes the library has a scenario here', function () {
    $actions = collect(glob(app_path('Actions/Library/*.php')) ?: [])
        ->map(fn (string $path): string => 'App\\Actions\\Library\\'.basename($path, '.php'))
        ->sort()->values()->all();

    expect(collect(array_keys(libraryWrites()))->sort()->values()->all())->toBe($actions);
});

test('a write announces what it changed', function (string $action) {
    enableGamesModule();
    enableBooksModule();
    enableComicsModule();
    // A followed person's titles are fetched by a queued sync this test has no provider for.
    Queue::fake();

    $scenario = libraryWrites()[$action];
    $user = User::factory()->create();
    [$event, $prepare, $write] = count($scenario) === 3 ? $scenario : [$scenario[0], fn (): null => null, $scenario[1]];
    $prepared = $prepare($user);

    Event::fake([$event]);
    $write($user, $prepared);

    Event::assertDispatched($event, fn (object $announced): bool => $announced->userId === $user->id);

    // And every history entry it wrote says where it came in from.
    expect(Play::query()->where('user_id', $user->id)->whereNull('source')->exists())->toBeFalse();
})->with(fn (): array => array_keys(libraryWrites()));
