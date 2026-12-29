<?php

use App\Actions\Library\CancelRewatch;
use App\Actions\Library\ClearUserData;
use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\SetMediaStatus;
use App\Actions\Library\StartRewatch;
use App\Actions\Library\UndoDrop;
use App\Actions\Library\UnmarkWatched;
use App\Actions\Media\ResolveNowPlaying;
use App\Actions\Media\ResolveUpNext;
use App\Actions\Media\RetireGoneTitle;
use App\Catalog\Data\IssueEntry;
use App\Catalog\GoneTitleFate;
use App\Catalog\IssueCatalog;
use App\Enums\MediaUserStatus;
use App\Jobs\RefreshCatalog;
use App\Library\LibraryHolders;
use App\Library\OrphanCheck;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Tracking\TrackingFactsQuery;
use App\Tracking\TrackingSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{MediaItem, MediaItem, MediaItem, MediaItem} */
function readingShelfSeries(): array
{
    enableComicsModule();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 3]]);
    $issues = [];

    foreach (['0', '500', '500A'] as $index => $number) {
        $issues[] = MediaItem::factory()->comic()->create([
            'type' => 'issue',
            'parent_id' => $series->id,
            'provider_ref' => '42:'.(100 + $index),
            'number' => $index + 1,
            'release_date' => '2025-01-01',
            'metadata' => ['issueNumber' => $number],
        ]);
    }

    return [$series, ...$issues];
}

test('a profile carries its own reading gap while the card shows the viewer action state', function () {
    [$series, $first, $second, $last] = readingShelfSeries();
    $reader = User::factory()->create();
    $viewer = User::factory()->create();
    app(MarkWatched::class)->execute($reader, $last, WatchedAt::now());
    app(MarkWatched::class)->execute($reader, $last, WatchedAt::now());
    app(DropAttempt::class)->execute($reader, $second, WatchedAt::now());
    app(MarkWatched::class)->execute($viewer, $first, WatchedAt::now());

    $reading = app(ResolveNowPlaying::class)->execute($reader);
    expect($reading)->toHaveCount(1)
        ->and($reading[0]->media->ref)->toBe($series->provider_ref)
        ->and($reading[0]->media->progressTotal)->toBe(3)
        ->and($reading[0]->nextPart->ref)->toBe($first->provider_ref)
        ->and($reading[0]->nextPart->issueNumber)->toBe('0')
        ->and($reading[0]->at)->toBe(now()->toISOString())
        ->and($reading[0]->progress)->toBe(1)
        ->and($reading[0]->remainingShare)->toBe(1 / 3)
        ->and(app(ResolveUpNext::class)->execute($reader))->toBe([]);

    $this->actingAs($viewer)->get(route('users.progress', ['user' => $reader->username]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)
        ->where('entries.0.media.type', 'comic')
        ->where('entries.0.watchedEpisodes', 1)
        ->where('entries.0.airedEpisodes', 3)
        ->where('entries.0.remainingEpisodes', 1)
        ->where('entries.0.skippedEpisodes', 1)
        ->where('entries.0.nextEpisode.ref', $first->provider_ref)
        ->where('entries.0.nextEpisode.issueNumber', '0')
        ->where('userStates.comic:42.nextEpisode.ref', $second->provider_ref)
        ->where('userStates.comic:42.nextEpisode.issueNumber', '500'));
    Http::assertNothingSent();
});

test('hold and drop hide the series while resuming and clearing it update the same shelf', function () {
    [$series, $first, $second] = readingShelfSeries();
    $user = User::factory()->create();
    app(MarkWatched::class)->execute($user, $first, WatchedAt::now());
    $reading = fn () => app(ResolveNowPlaying::class)->execute($user);

    app(SetMediaStatus::class)->execute($user, $series, MediaUserStatus::OnHold);
    expect($reading())->toBe([]);
    $this->actingAs($user)->get(route('users.progress', ['user' => $user->username]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)
        ->where('entries.0.section', 'on_hold')
        ->where('entries.0.upNext', null)
        ->where('entries.0.nextEpisode.ref', $second->provider_ref));

    app(SetMediaStatus::class)->execute($user, $series, null);
    expect($reading())->toHaveCount(1);
    app(DropAttempt::class)->execute($user, $series, WatchedAt::now());
    expect($reading())->toBe([]);
    app(UndoDrop::class)->execute($user, $series);
    expect($reading()[0]->progress)->toBe(1);
    app(UnmarkWatched::class)->execute($user, $series);
    expect($reading())->toBe([]);
    Http::assertNothingSent();
});

test('a completed series returns only during its next reading cycle', function () {
    [$series, $first, $second, $last] = readingShelfSeries();
    $user = User::factory()->create();
    $reading = fn () => app(ResolveNowPlaying::class)->execute($user);
    app(MarkWatched::class)->execute($user, $first, WatchedAt::now());
    app(DropAttempt::class)->execute($user, $second, WatchedAt::now());
    app(MarkWatched::class)->execute($user, $last, WatchedAt::now());
    expect($reading())->toBe([]);

    app(StartRewatch::class)->execute($user, $series);
    expect($reading())->toHaveCount(1)
        ->and($reading()[0]->nextPart->ref)->toBe($first->provider_ref)
        ->and($reading()[0]->remainingShare)->toBe(1.0);
    app(MarkWatched::class)->execute($user, $second, WatchedAt::now());
    projectLibrary($user);
    expect($reading()[0]->progress)->toBe(1)
        ->and($reading()[0]->remainingShare)->toBe(2 / 3);
    app(CancelRewatch::class)->execute($user, $series);
    expect($reading())->toBe([]);
    Http::assertNothingSent();
});

test('a legacy counter leaves the reading shelf when the index shrinks to the parts already read', function () {
    [$series, , , $last] = readingShelfSeries();
    $reader = User::factory()->create();
    MediaUserState::factory()->for($reader)->for($series, 'mediaItem')->create([
        'status' => MediaUserStatus::InProgress, 'progress' => 2,
    ]);
    projectLibrary($reader);
    $reading = fn () => app(ResolveNowPlaying::class)->execute($reader);
    expect($reading())->toHaveCount(1)
        ->and($reading()[0]->progress)->toBe(2);

    $last->update(['gone_at' => now()]);
    $series->update(['metadata' => ['issues' => 2]]);
    refreshTitle($series);
    expect($reading())->toBe([]);

    $last->update(['gone_at' => null]);
    $series->update(['metadata' => ['issues' => 3]]);
    refreshTitle($series);
    expect($reading())->toHaveCount(1)
        ->and($reading()[0]->progress)->toBe(2);
    Http::assertNothingSent();
});

test('undated readings keep their series tracked without inventing activity dates', function () {
    [$series, $first] = readingShelfSeries();
    $user = User::factory()->create();
    DB::table('undated_issue_reads')->insert(['user_id' => $user->id, 'media_item_id' => $first->id]);
    projectLibrary($user);

    $tracking = app(TrackingFactsQuery::class);
    expect($tracking->forUser($user)[$series->id]->source())->toBe(TrackingSource::Activity)
        ->and($tracking->forRoot($series)[$user->id]->source())->toBe(TrackingSource::Activity);
    $reading = app(ResolveNowPlaying::class)->execute($user);
    expect($reading)->toHaveCount(1)
        ->and($reading[0]->progress)->toBe(1)
        ->and($reading[0]->at)->toBeNull();
    Http::assertNothingSent();
});

test('a withdrawn issue leaves the count and returns with the same history', function (bool $dated) {
    [$series, $first] = readingShelfSeries();
    $reader = User::factory()->create();
    $other = User::factory()->create();
    if ($dated) {
        app(MarkWatched::class)->execute($reader, $first, WatchedAt::now());
    } else {
        DB::table('undated_issue_reads')->insert(['user_id' => $reader->id, 'media_item_id' => $first->id]);
        projectLibrary($reader);
    }
    $index = [
        new IssueEntry('100', '0', 'Prelude', 0),
        new IssueEntry('101', '500', 'A new beginning', 1),
        new IssueEntry('102', '500A', 'An interlude', 2),
    ];
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($series, array_slice($index, 1));
    expect($first->refresh()->gone_at)->not->toBeNull()
        ->and(app(ResolveNowPlaying::class)->execute($reader))->toBe([]);
    $this->actingAs($reader)->get(route('library.archived'))->assertInertia(fn (Assert $page) => $page
        ->has('parts', 1)
        ->where('parts.0.media.type', 'issue')
        ->where('parts.0.media.extra.removedFromShow', $series->provider_ref)
        ->where('parts.0.media.extra.issueNumber', '0')
        ->has('choices', 0));
    $this->actingAs($other)->get(route('library.archived'))->assertInertia(fn (Assert $page) => $page->has('parts', 0));

    $catalog->refresh($series, $index);
    expect($first->refresh()->gone_at)->toBeNull()
        ->and(app(ResolveNowPlaying::class)->execute($reader)[0]->progress)->toBe(1);
    $this->actingAs($reader)->get(route('library.archived'))->assertInertia(fn (Assert $page) => $page->has('parts', 0));
    Http::assertNothingSent();
})->with(['dated reading' => true, 'undated reading' => false]);

test('clearing one library preserves a withdrawn series kept by another reader without dated history', function () {
    [$series, $first] = readingShelfSeries();
    $reader = User::factory()->create();
    $other = User::factory()->create();
    DB::table('undated_issue_reads')->insert([
        ['user_id' => $reader->id, 'media_item_id' => $first->id],
        ['user_id' => $other->id, 'media_item_id' => $first->id],
    ]);
    projectEveryLibrary();
    app(ClearUserData::class)->execute($reader);
    projectEveryLibrary();

    $holders = app(LibraryHolders::class);
    expect(app(ResolveNowPlaying::class)->execute($reader))->toBe([])
        ->and($holders->userIds(collect([$first->id]))->all())->toBe([$other->id])
        ->and($holders->unreferencedOf([$series->id]))->toBe([])
        ->and($holders->unreferencedOf([$series->id], OrphanCheck::ProviderRemoval))->toBe([]);

    Http::fake(['*/volume/4050-42/*' => Http::response(['status_code' => 101])]);
    RefreshCatalog::queueTask();
    expect($series->refresh()->gone_at)->not->toBeNull()
        ->and($reader->notifications()->count())->toBe(0)
        ->and($other->notifications()->sole()->data['event'])->toBe('titles_removed');
    $this->actingAs($reader)->get(route('library.archived'))->assertInertia(fn (Assert $page) => $page->has('titles', 0));
    $this->actingAs($other)->get(route('library.archived'))->assertInertia(fn (Assert $page) => $page
        ->has('titles', 1)
        ->where('titles.0.media.ref', $series->provider_ref));
    app(ClearUserData::class)->execute($other);
    expect(app(RetireGoneTitle::class)->execute($series))->toBe(GoneTitleFate::Deleted);
    Http::assertSentCount(1);
});

test('withdrawing a series cannot make its future issue readable after a rebuild', function () {
    [$series, $first, $second, $last] = readingShelfSeries();
    $reader = User::factory()->create();
    $last->update(['release_date' => today()->addMonth()]);
    app(MarkWatched::class)->execute($reader, $first, WatchedAt::now());
    app(MarkWatched::class)->execute($reader, $second, WatchedAt::now());
    expect(app(ResolveNowPlaying::class)->execute($reader))->toBe([]);

    app(RetireGoneTitle::class)->execute($series);
    projectLibrary($reader);
    expect($last->refresh()->hasAired(today()))->toBeFalse()
        ->and(app(ResolveNowPlaying::class)->execute($reader))->toBe([]);
    Http::assertNothingSent();
});

test('switching comics off hides held and active counters without deleting them', function () {
    $reader = User::factory()->create();
    foreach ([MediaUserStatus::InProgress, MediaUserStatus::OnHold] as $status) {
        $series = MediaItem::factory()->comic()->create();
        MediaUserState::factory()->for($reader)->for($series, 'mediaItem')->create(['status' => $status, 'progress' => 3]);
    }
    projectLibrary($reader);

    expect(app(ResolveNowPlaying::class)->execute($reader))->toBe([]);
    $this->actingAs($reader)->get(route('users.progress', ['user' => $reader->username]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->has('entries', 0));
    expect(MediaUserState::query()->where('user_id', $reader->id)->count())->toBe(2);
    Http::assertNothingSent();
});

test('a finished comic from before issue indexing does not restart before the first index arrives', function () {
    enableComicsModule();
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 3]]);
    Play::factory()->for($reader)->for($series, 'mediaItem')->create(['amount' => 3]);
    projectLibrary($reader);

    expect(app(ResolveNowPlaying::class)->execute($reader))->toBe([]);
    Http::assertNothingSent();
});

test('the reading shelf offers the first available gap and sends that issue’s own action state', function () {
    [$series, $first, $second, $last] = readingShelfSeries();
    $reader = User::factory()->create();
    $this->actingAs($reader);
    $last->update(['poster_path' => '/last.jpg']);
    $series->update(['poster_path' => '/series.jpg']);
    app(MarkWatched::class)->execute($reader, $first, WatchedAt::now());
    app(DropAttempt::class)->execute($reader, $second, WatchedAt::now());
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.media.posterPath', '/series.jpg')
        ->where('playing.0.nextPart.type', 'issue')
        ->where('playing.0.nextPart.ref', $last->provider_ref)
        ->where('playing.0.nextPart.extra.issueNumber', '500A')
        ->where('playing.0.nextPart.posterPath', '/last.jpg')
        ->where('userStates.issue:42:102.watched', false)
        ->where('userStates.comic:42.watchedEpisodes', 1)
        ->where('userStates.comic:42.skippedEpisodes', 1));

    app(UnmarkWatched::class)->execute($reader, $first);
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.nextPart.ref', $first->provider_ref));
    Http::assertNothingSent();
});

test('until the first index arrives an old reading counter has no invented issue', function () {
    enableComicsModule();
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['metadata' => ['issues' => 715]]);
    MediaUserState::factory()->for($reader)->for($series, 'mediaItem')->create(['status' => MediaUserStatus::InProgress, 'progress' => 500]);
    projectLibrary($reader);
    $this->actingAs($reader)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.media.ref', $series->provider_ref)->where('playing.0.nextPart', null));
    Http::assertNothingSent();
});

test('newest release sorts a reading series by its next issue alongside books', function () {
    enableBooksModule();
    [$series, $first, $second] = readingShelfSeries();
    $series->update(['release_date' => '1940-01-01']);
    $second->update(['release_date' => '2025-02-01']);
    $book = MediaItem::factory()->book()->create(['release_date' => '2024-01-01']);
    $reader = User::factory()->create(['preferences' => ['up_next_sort' => 'released']]);
    MediaUserState::factory()->for($reader)->for($book, 'mediaItem')->create(['status' => MediaUserStatus::InProgress, 'progress' => 2]);
    app(MarkWatched::class)->execute($reader, $first, WatchedAt::now());
    projectLibrary($reader);
    $shelf = app(ResolveNowPlaying::class)->execute($reader);
    expect($shelf)->toHaveCount(2)->and($shelf[0]->nextPart?->ref)->toBe($second->provider_ref)
        ->and($shelf[1]->media->ref)->toBe($book->provider_ref);
    Http::assertNothingSent();
});
