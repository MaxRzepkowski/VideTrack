<?php

use App\Accounts\UserCalendar;
use App\Actions\Library\BackfillIssueReads;
use App\Actions\Library\CaptureIssueReads;
use App\Actions\Media\RemoveOrphanTitles;
use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Catalog\ProgressTotals;
use App\Catalog\ProviderException;
use App\Catalog\TitleStore;
use App\Enums\PositionStatus;
use App\Events\Media\TitleRefreshed;
use App\Library\BackfillOutcome;
use App\Library\Data\IssueReadMapping;
use App\Library\Events\IssueReadsRemoved;
use App\Library\Events\IssueReadsRestored;
use App\Library\Events\PlayAmountChanged;
use App\Library\LibraryProjector;
use App\Library\LibraryStates;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use App\Models\WatchCycle;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function readingSeries(int $size = 4, array $saleDates = []): User
{
    enableComicsModule();
    $entries = array_map(fn (int $number) => ['id' => 100 + $number, 'issue_number' => (string) $number, 'name' => "Part $number"], range(0, $size - 1));
    $row = fn (int $id) => ['id' => $id, 'volume' => ['id' => 42], 'cover_date' => '2001-01-31', 'store_date' => $saleDates[$id] ?? '2000-12-15'];
    Http::fake([
        '*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 42, 'name' => 'The Signal', 'issues' => $entries, 'count_of_issues' => $size]]),
        '*/issues/*' => fn (Request $r) => Http::response(['status_code' => 1, 'results' => array_map($row, array_column(array_slice($entries, (int) $r['offset'], 100), 'id'))]),
        '*/issue/*' => function (Request $r) use ($row) {
            preg_match('/4000-(\d+)/', $r->url(), $ids);

            return Http::response(['status_code' => 1, 'results' => $row((int) $ids[1])]);
        },
    ]);
    $user = User::factory()->create();
    test()->actingAs($user);

    return $user;
}

test('removing progress clears dated issues and a fresh start counts all four distinct reads', function () {
    $reader = readingSeries(5);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:101']), ['watched_at' => 'now'])->assertCreated();
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null, 'discard_progress' => true])->assertOk();
    $this->get(route('users.history', ['user' => $reader]))->assertInertia(fn (Assert $page) => $page->has('entries', 0));
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.issue:42:101.watched', false)->where('userStates.comic:42.inProgress', false));
    foreach ([100, 101, 102, 103] as $id) {
        $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => "42:$id"]), ['watched_at' => 'now'])->assertCreated();
    }
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watchedEpisodes', 4)->where('userStates.comic:42.airedEpisodes', 5));
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'comic', 'ref' => '42']))->assertOk();
    expect(Play::query()->count())->toBe(0);
});

test('a new reading cycle can be started and undone without corrupting the completed one', function () {
    readingSeries();
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'all_issues' => true])->assertCreated();
    $this->postJson(route('ui.media.cycles.store', ['type' => 'comic', 'ref' => '42']))->assertSuccessful();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.cycle', 2)->where('userStates.issue:42:101.watched', false));
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:101']), ['watched_at' => 'now'])->assertCreated();
    $this->deleteJson(route('ui.media.cycles.destroy', ['type' => 'comic', 'ref' => '42']), ['cycle' => 2])->assertOk();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.cycle', 1)->where('userStates.comic:42.watched', true));
});

/** Simulate a saved volume from before an issue index was ever persisted. */
function legacyReadingSeries(?string $closed, ?int $count, array $saleDates = []): User
{
    $reader = readingSeries(saleDates: $saleDates);
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $position = ['user_id' => $reader->id, 'media_item_id' => $comic->id];
    if ($closed === null) {
        MediaUserState::factory()->create($position + ['status' => 'in_progress', 'progress' => $count]);
    } else {
        Play::factory()->create($position + ['watched_at' => '2020-05-01', 'outcome' => $closed, 'amount' => $count]);
    }
    projectLibrary($reader);

    return $reader;
}

test('removing a legacy issue before the first dated read preserves the other identities', function (?string $closed) {
    $reader = legacyReadingSeries($closed, 2);
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '42']))->assertOk()->assertJsonPath('data.0.watchedEpisodes', 2)->assertJsonPath('data.0.airedEpisodes', 4);
    Http::assertNothingSent();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.issue:42:100.watched', true)
        ->where('userStates.comic:42.watchedEpisodes', 2)->where('userStates.comic:42.nextEpisode.issueNumber', '2'));
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:100']))->assertOk()->assertJsonPath('states.comic:42.watchedEpisodes', 1);
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.issue:42:100.watched', false)
        ->where('userStates.issue:42:101.watched', true)->where('userStates.issue:42:101.plays', 0)
        ->where('userStates.comic:42.nextEpisode.issueNumber', '0'));
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:101']))->assertOk()->assertJsonPath('states.comic:42.watchedEpisodes', 0);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.inProgress', false)
        ->where('userStates.comic:42.status', null)->where('userStates.comic:42.progress', null));
    expect(Play::query()->count())->toBe($closed === null ? 0 : 1);
})->with([null, 'completed']);

test('a volume completed before the upgrade keeps its dated history in the implicit cycle only', function (?int $count) {
    $reader = legacyReadingSeries('completed', $count);
    $this->postJson(route('ui.media.cycles.store', ['type' => 'comic', 'ref' => '42']))->assertCreated();
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'next_issue' => true])->assertCreated()
        ->assertJsonPath('data.ref', '42:100')->assertJsonPath('states.comic:42.watchedEpisodes', 1);
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '42']))->assertOk()->assertJsonPath('data.1.watchedEpisodes', 4)
        ->assertJsonPath('data.1.completed', true)->assertJsonPath('data.1.plays', 1);
    $this->deleteJson(route('ui.media.cycles.destroy', ['type' => 'comic', 'ref' => '42']), ['cycle' => 2])->assertOk();
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watched', true)
        ->where('userStates.comic:42.watchedEpisodes', 4)->where('userStates.issue:42:103.watched', true));
    expect(Play::query()->sole()->watched_at->toDateString())->toBe('2020-05-01');
})->with([4, null]);

test('resuming a dropped pre-upgrade counter goes to the first unread issue without a dated prefix', function () {
    legacyReadingSeries('dropped', 2);
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null])->assertOk()
        ->assertJsonPath('states.comic:42.watchedEpisodes', 2)->assertJsonPath('states.comic:42.status', null);
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'next_issue' => true])->assertCreated()
        ->assertJsonPath('data.ref', '42:102')->assertJsonPath('states.comic:42.watchedEpisodes', 3);
    expect(Play::query()->count())->toBe(1);
});

test('a resumed legacy reader gets no suggestion to skip the earlier issues', function () {
    legacyReadingSeries(null, 2);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now', 'ask_earlier' => true])->assertCreated()
        ->assertJsonPath('states.comic:42.watchedEpisodes', 3)
        ->assertJsonPath('states.comic:42.nextEpisode.issueNumber', '2');
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'comic', 'ref' => '42']))->assertOk()->assertJsonPath('states.comic:42.progress', null);
    expect(Play::query()->count())->toBe(0);
});

test('older completions cannot take the place of the newly mapped attempt', function (int $count) {
    $reader = legacyReadingSeries(null, $count);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $previous = Play::factory()->for($reader)->for($comic, 'mediaItem')->create(['amount' => 4, 'watched_at' => '2020-05-01', 'outcome' => 'completed']);
    projectLibrary($reader);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated()->assertJsonPath('states.comic:42.watchedEpisodes', $count + 1);
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watchedEpisodes', $count + 1)
        ->where('userStates.issue:42:101.watched', false));
    expect($previous->fresh()->amount)->toBe(4)->and($previous->fresh()->issues_mapped)->toBeTrue();
})->with([0, 1]);

test('an undated read cannot be silently replaced by a skip', function () {
    legacyReadingSeries(null, 2);
    $this->putJson(route('ui.media.status.update', ['type' => 'issue', 'ref' => '42:100']), ['status' => 'dropped'])->assertUnprocessable();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watchedEpisodes', 2)
        ->where('userStates.issue:42:100.watched', true));
    expect(Play::query()->count())->toBe(0);
});

test('a late counter from a different client cannot overwrite individual reads', function () {
    readingSeries();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    foreach ([['set' => 2], ['add' => 1], ['set' => 4]] as $body) {
        $this->putJson(route('ui.media.progress.update', ['type' => 'comic', 'ref' => '42']), $body)->assertUnprocessable();
    }
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watchedEpisodes', 1)
        ->where('userStates.comic:42.nextEpisode.issueNumber', '0'));
    expect(Play::query()->count())->toBe(1);
});

test('a legacy client finishing a volume records one original completion and no invented dates', function () {
    legacyReadingSeries(null, 2);
    $this->putJson(route('ui.media.progress.update', ['type' => 'comic', 'ref' => '42']), ['set' => 4])->assertOk();
    $this->putJson(route('ui.media.progress.update', ['type' => 'comic', 'ref' => '42']), ['set' => 4])->assertOk();
    Http::assertNothingSent();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watched', true)
        ->where('userStates.comic:42.watchedEpisodes', 4)->where('userStates.issue:42:103.plays', 0));
    expect(Play::query()->sole()->amount)->toBe(4);
});

test('a volume with no releases yet is not mistaken for one without a local index', function () {
    readingSeries(saleDates: array_fill(100, 4, now()->addYear()->toDateString()));
    $comic = app(TitleStore::class)->persist('comic', '42', 'en');
    MediaItem::query()->where('parent_id', $comic->id)->update(['release_date' => now()->addYear()]);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.airedEpisodes', 0)
        ->where('userStates.comic:42.nextEpisode', null));
});

test('removing the legacy completion removes only the reads it supplied', function () {
    $reader = legacyReadingSeries('completed', 2);
    $completion = Play::query()->sole();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    $this->deleteJson(route('ui.plays.destroy', ['play' => $completion]))->assertOk();
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watchedEpisodes', 1)
        ->where('userStates.issue:42:100.watched', false)->where('userStates.issue:42:103.watched', true));
});

test('earlier skips omit known future releases even when their printed number is lower', function () {
    readingSeries(saleDates: [101 => now()->addYear()->toDateString()]);
    $comic = app(TitleStore::class)->persist('comic', '42', 'en');
    $future = MediaItem::query()->where('parent_id', $comic->id)->where('number', 2)->sole();
    $future->update(['release_date' => now()->addYear()]);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now', 'ask_earlier' => true])->assertConflict()->assertJsonPath('meta.earlierIssues', 2);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now', 'drop_earlier' => 2])->assertCreated()
        ->assertJsonPath('states.comic:42.skippedEpisodes', 2);
    expect(Play::query()->where('media_item_id', $future->id)->exists())->toBeFalse();
});

test('neither a partial completion nor a corrected drop can turn a reading into a counter', function () {
    readingSeries();
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'amount' => 1])->assertUnprocessable();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => 'dropped'])->assertOk();
    $drop = Play::query()->where('outcome', 'dropped')->sole();
    $this->patchJson(route('ui.plays.update', ['play' => $drop]), ['amount' => 3])->assertUnprocessable();
    expect($drop->fresh()->amount)->toBeNull()->and(Play::query()->count())->toBe(2);
});

test('a later date correction cannot shift an old reading onto the following issue in the cycle dialog', function () {
    $reader = legacyReadingSeries(null, 2, [100 => now()->addYear()->toDateString()]);
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => 42]), ['status' => 'on_hold'])->assertOk();
    MediaItem::query()->where('provider_ref', '42:100')->update(['release_date' => now()->addYear()]);
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watchedEpisodes', 1)->where('userStates.comic:42.airedEpisodes', 3)
        ->where('userStates.issue:42:102.watched', false));
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => 42]))->assertOk()
        ->assertJsonPath('data.0.watchedEpisodes', 1)->assertJsonPath('data.0.airedEpisodes', 3);
});

test('declining a series action cannot mark the entire volume by accident', function () {
    readingSeries();
    foreach (['next_issue', 'all_issues'] as $action) {
        $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => 42]), ['watched_at' => 'now', $action => false])->assertUnprocessable();
    }
    Http::assertNothingSent();
    expect(Play::query()->count())->toBe(0);
});

test('a volume dropped without a reading cannot acquire a counter through its history', function () {
    readingSeries();
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => 42]), ['status' => 'dropped'])->assertOk();
    $drop = Play::query()->sole();
    $this->patchJson(route('ui.plays.update', ['play' => $drop]), ['amount' => 3])->assertUnprocessable();
    expect($drop->fresh()->amount)->toBeNull();
});

test('the library retains the original count before an issue was ever fetched', function (?string $closed, int $count, int $cycles) {
    $reader = legacyReadingSeries($closed, $count);
    app(LibraryProjector::class)->rebuild($reader);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $state = app(LibraryStates::class)->resolveItem($reader, $comic);
    Http::assertNothingSent();

    expect($state->watched)->toBe($closed === 'completed')
        ->and($state->watchedEpisodes)->toBe($count)
        ->and($state->airedEpisodes)->toBe(4)
        ->and($state->completedCycles)->toBe($cycles);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watchedEpisodes', $count)
        ->where('userStates.comic:42.watched', $state->watched));
    expect($comic->children()->exists())->toBeFalse();
})->with([[null, 2, 0], ['completed', 4, 1], ['dropped', 2, 0]]);

test('the earlier drop before another attempt is history even after a reading and a resume', function (?string $closed) {
    $reader = legacyReadingSeries($closed, $closed === 'completed' ? 4 : 2);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $previous = Play::factory()->for($reader)->for($comic, 'mediaItem')->create(['amount' => 2, 'watched_at' => '2020-03-01', 'outcome' => 'dropped']);
    projectLibrary($reader);
    $state = app(LibraryStates::class)->resolveItem($reader, $comic);
    expect($state->status === PositionStatus::Dropped)->toBe($closed === 'dropped');
    $action = route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])
        ->assertCreated()->assertJsonPath('states.comic:42.status', null);
    $this->putJson($action, ['status' => 'dropped'])->assertOk()->assertJsonPath('data.state.status', 'dropped');
    $this->putJson($action, ['status' => null])->assertOk()->assertJsonPath('data.state.status', null);
    projectLibrary($reader);
    expect($previous->fresh()?->watched_at?->toDateString())->toBe('2020-03-01')
        ->and($previous->fresh()?->amount)->toBe(2)
        ->and(app(LibraryStates::class)->resolveItem($reader, $comic)->status)->toBeNull();
})->with([null, 'dropped', 'completed']);

test('an incomplete list cannot consume a legacy completion when a new cycle starts', function (?int $count) {
    enableComicsModule();
    $reader = User::factory()->create();
    $this->actingAs($reader);
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '47', 'metadata' => ['issues' => 4]]);
    $completed = Play::factory()->for($reader)->for($series, 'mediaItem')->create(['outcome' => 'completed', 'amount' => $count, 'watched_at' => '2020-03-01']);
    projectLibrary($reader);
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 47, 'name' => 'Signal', 'count_of_issues' => 4, 'issues' => [['id' => 12, 'issue_number' => '1']]]])]);
    $url = route('ui.media.cycles.store', ['type' => 'comic', 'ref' => '47']);
    $this->postJson($url)->assertServiceUnavailable();
    expect($completed->fresh()->issues_mapped)->toBeFalse()
        ->and(WatchCycle::query()->count())->toBe(0);
    $entries = array_map(fn (int $i) => new IssueEntry((string) (12 + $i), (string) $i, 'Title '.$i, $i), range(0, 3));
    app(IssueCatalog::class)->refresh($series, $entries);
    $this->postJson($url)->assertCreated();
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '47']))->assertOk()
        ->assertJsonPath('data.1.watchedEpisodes', 4)->assertJsonPath('data.1.airedEpisodes', 4);
})->with([null, 4]);

test('an undated read can be skipped in a new cycle and its removal announces a history change', function () {
    $reader = legacyReadingSeries(null, 2);
    $series = ['type' => 'comic', 'ref' => '42'];
    $this->postJson(route('ui.media.cycles.store', $series))->assertCreated();
    $this->putJson(route('ui.media.status.update', ['type' => 'issue', 'ref' => '42:100']), ['status' => 'dropped'])->assertOk()
        ->assertJsonPath('states.comic:42.skippedEpisodes', 1)->assertJsonPath('states.comic:42.watchedEpisodes', 0);
    $this->deleteJson(route('ui.media.cycles.destroy', $series), ['cycle' => 2])->assertOk()->assertJsonPath('states.comic:42.watchedEpisodes', 2);
    $removed = [];
    Event::listen(IssueReadsRemoved::class, function (IssueReadsRemoved $event) use (&$removed) {
        $removed[] = $event->userId;
    });
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:100']))->assertOk()->assertJsonPath('states.comic:42.watchedEpisodes', 1);
    expect($removed)->toBe([$reader->id]);
});

test('an undated issue has the same availability on the model, in the tree and in upcoming releases', function () {
    $reader = readingSeries();
    $comic = app(TitleStore::class)->persist('comic', '42', 'en');
    $issue = $comic->children()->orderBy('number')->firstOrFail();
    $today = UserCalendar::of($reader)->today();
    $query = fn () => MediaItem::query()->whereKey($issue->id);

    expect($issue->release_date)->toBeNull()
        ->and($issue->hasAired($today))->toBeTrue()
        ->and($query()->withAiredFlag($today)->value('aired'))->toBe(1)
        ->and($query()->notYetAired($today)->exists())->toBeFalse();

    $issue->update(['release_date' => $today->copy()->addDay()]);
    expect($issue->hasAired($today))->toBeFalse()
        ->and($query()->withAiredFlag($today)->value('aired'))->toBe(0)
        ->and($query()->notYetAired($today)->exists())->toBeTrue();
});

test('a complete index updates the shared total without overwriting titles on sparse responses', function () {
    enableComicsModule();
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 2, 'publisher' => 'North']]);
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($comic, [new IssueEntry('10', '0', 'The Signal', 0), new IssueEntry('20', '1', '#1', 1)]);
    $catalog->refresh($comic, [
        new IssueEntry('10', '0', '#0', 0),
        new IssueEntry('20', '2A', '#2A', 1),
        new IssueEntry('25', '3', 'Afterglow', 2),
    ]);

    $comic->refresh();
    expect($comic->metadata)->toBe(['issues' => 3, 'publisher' => 'North'])
        ->and($comic->children()->orderBy('number')->pluck('title')->all())->toBe(['The Signal', '#2A', 'Afterglow']);

    $catalog->ensure($comic);
    Http::assertNothingSent();
});

test('a backdated drop after mapping a completed volume is idempotent and can still be undone', function (string $resume) {
    $user = legacyReadingSeries('completed', 4);
    $url = route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']);
    foreach (range(1, 3) as $retry) {
        $this->putJson($url, ['status' => 'dropped', 'dropped_at' => '2019-02-02'])
            ->assertOk()->assertJsonPath('data.state.status', 'dropped');
    }

    expect($user->plays()->where('outcome', 'dropped')->count())->toBe(1);
    if ($resume === 'read') {
        $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    } else {
        $this->putJson($url, ['status' => $resume === 'hold' ? 'on_hold' : null])->assertOk();
    }
    expect($user->plays()->where('outcome', 'dropped')->count())->toBe(0)
        ->and(UndoneDrop::query()->sole()->dropped_at->toDateString())->toBe('2019-02-02')
        ->and($user->plays()->where('watched_at', '2020-05-01 00:00:00')->count())->toBe(1);
})->with(['resume', 'read', 'hold']);

test('the first complete local index anchors the original counter across renumbering', function (?string $closed) {
    $user = legacyReadingSeries($closed, 2);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($comic, $catalog->index($comic));
    $new = array_map(fn (int $id, int $i) => new IssueEntry((string) $id, (string) $i, "Volume $id", $i), [103, 100, 101, 102], range(0, 3));
    $catalog->refresh($comic, $new);
    app(LibraryProjector::class)->rebuild($user);
    $states = app(LibraryStates::class);
    expect($states->resolveItem($user, $comic)->nextEpisode?->ref)->toBe('42:103')
        ->and($states->resolveItem($user, $comic->children()->where('provider_ref', '42:101')->firstOrFail())->watched)->toBeTrue()
        ->and($user->plays()->count())->toBe($closed === null ? 0 : 1);
})->with([null, 'dropped', 'completed']);

test('a completed volume without a known size stays completed until the first index supplies the size', function () {
    $user = legacyReadingSeries('completed', null);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $comic->update(['metadata' => null]);
    app(LibraryProjector::class)->rebuild($user);
    expect(app(LibraryStates::class)->resolveItem($user, $comic)->watched)->toBeTrue();
    Http::assertNothingSent();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watchedEpisodes', 4)->where('userStates.issue:42:103.watched', true));
    expect($comic->children()->exists())->toBeFalse();
    $catalog = app(IssueCatalog::class);
    $order = $catalog->index($comic);
    $catalog->refresh($comic, $order);
    $catalog->refresh($comic, [...$order, new IssueEntry('104', '4', 'New', 4)]);
    app(LibraryProjector::class)->rebuild($user);
    $state = app(LibraryStates::class)->resolveItem($user, $comic);
    expect($state->watchedEpisodes)->toBe(4)
        ->and($state->nextEpisode?->ref)->toBe('42:104')
        ->and($user->plays()->count())->toBe(1);
});

test('a later restore of undated issues respects corrections only on the account that made them', function (?string $closed) {
    $reader = legacyReadingSeries($closed, 2);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => '2024-01-03'])->assertCreated();
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:100']))->assertOk();
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $removed = $comic->children()->where('provider_ref', '42:100')->sole();
    $mapping = new IssueReadMapping([$removed]);
    $restore = app(BackfillIssueReads::class);
    expect($restore->execute($reader, $comic, $mapping))->toBe(BackfillOutcome::Present)
        ->and($restore->execute(User::factory()->create(), $comic, $mapping))->toBe(BackfillOutcome::Written);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watchedEpisodes', 2)->where('userStates.comic:42.nextEpisode.issueNumber', '0')
        ->where('userStates.issue:42:100.watched', false));
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:100']), ['watched_at' => 'now'])
        ->assertCreated()->assertJsonPath('states.comic:42.watchedEpisodes', 3);
})->with([null, 'dropped']);

test('clearing a whole series withdraws the undated reads that are still waiting for a match', function () {
    $reader = legacyReadingSeries(null, 2);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $restore = app(BackfillIssueReads::class);
    expect($restore->execute($reader, $comic, new IssueReadMapping([], ['42:102'])))->toBe(BackfillOutcome::Written);
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'comic', 'ref' => '42']))->assertOk();
    expect(app(RemoveOrphanTitles::class)->execute([$comic->id]))->toBe(0);
    expect($restore->execute($reader, $comic, new IssueReadMapping($comic->children()->where('number', '<=', 3)->get()->all())))
        ->toBe(BackfillOutcome::Present);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.inProgress', false)->where('userStates.issue:42:100.watched', false)
        ->where('userStates.issue:42:102.watched', false));
});

test('a stale client cannot reintroduce a counter after the last undated correction but a fresh jump is offered', function () {
    legacyReadingSeries(null, 2);
    foreach (['42:100', '42:101'] as $ref) {
        $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => $ref]))->assertOk();
    }
    $this->putJson(route('ui.media.progress.update', ['type' => 'comic', 'ref' => '42']), ['set' => 2])->assertUnprocessable();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now', 'ask_earlier' => true])
        ->assertConflict()->assertJsonPath('meta.earlierIssues', 3);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])
        ->assertCreated()->assertJsonPath('states.comic:42.watchedEpisodes', 1);
});

test('one counter ahead of the catalog waits for a longer index without stopping another reader’s refresh', function () {
    $reader = legacyReadingSeries(null, 7);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $other = User::factory()->create();
    MediaUserState::factory()->for($other)->for($comic, 'mediaItem')->create(['status' => 'in_progress', 'progress' => 2]);
    $catalog = app(IssueCatalog::class);
    $order = $catalog->index($comic);
    $catalog->refresh($comic, $order);
    $larger = [new IssueEntry('99', '-1', 'Prelude', 4), ...$order, new IssueEntry('104', '4', 'New', 5), new IssueEntry('105', '5', 'Finale', 6)];
    $catalog->refresh($comic, $larger);
    $states = app(LibraryStates::class);
    app(LibraryProjector::class)->rebuild($reader);
    app(LibraryProjector::class)->rebuild($other);
    expect($states->resolveItem($reader, $comic)->watchedEpisodes)->toBe(7)
        ->and($states->resolveItem($other, $comic)->nextEpisode?->ref)->toBe('42:99')
        ->and($states->resolveItem($other, $comic)->watchedEpisodes)->toBe(2);
});

test('a partial previous order cannot permanently skip the missing middle issue', function (?string $closed) {
    $reader = legacyReadingSeries($closed, 2);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $catalog = app(IssueCatalog::class);
    $order = $catalog->index($comic);
    $catalog->refresh($comic, $order);
    $comic->children()->where('number', 2)->delete();
    $catalog->refresh($comic, $order);
    projectLibrary($reader);
    $states = app(LibraryStates::class);
    expect($states->resolveItem($reader, $comic)->nextEpisode?->ref)->toBe('42:102')
        ->and($states->resolveItem($reader, $comic->children()->where('number', 2)->sole())->watched)->toBeTrue();
})->with([null, 'dropped', 'completed']);

test('an old whole completion keeps the length known before its very first complete index', function (bool $refresh) {
    $reader = legacyReadingSeries('completed', null);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $comic->update(['metadata' => ['issues' => 3]]);
    $catalog = app(IssueCatalog::class);
    if ($refresh) {
        app(TitleStore::class)->refresh($comic, 'en');
    } else {
        $catalog->ensure($comic);
    }
    projectLibrary($reader);
    $state = app(LibraryStates::class)->resolveItem($reader, $comic->refresh());
    expect($state->watchedEpisodes)->toBe(3)
        ->and($state->nextEpisode?->ref)->toBe('42:103')
        ->and($state->watched)->toBeFalse();
})->with([true, false]);

test('paused and dropped counters have the same reading flag as their indexed series', function (string $status) {
    $reader = legacyReadingSeries($status === 'dropped' ? $status : null, 2);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    if ($status === 'on_hold') {
        $reader->mediaStates()->update(['status' => $status]);
    }
    projectLibrary($reader);
    $states = app(LibraryStates::class);
    $before = $states->resolveItem($reader, $comic);
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($comic, $catalog->index($comic));
    projectLibrary($reader);
    $after = $states->resolveItem($reader, $comic);
    expect($before->inProgress)->toBe($after->inProgress)
        ->and($after->status?->value)->toBe($status);
})->with(['on_hold', 'dropped']);

test('a count-only refresh protects both the original reading and an existing order', function (bool $indexed) {
    enableComicsModule();
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 3]]);
    $completed = Play::factory()->for($reader)->for($series, 'mediaItem')->create(['outcome' => 'completed', 'amount' => null]);
    $order = array_map(fn (int $id) => new IssueEntry((string) $id, (string) $id, "Issue $id", $id - 1), range(1, 4));
    $catalog = app(IssueCatalog::class);
    if ($indexed) {
        $catalog->refresh($series, array_slice($order, 0, 3));
    }

    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => ['id' => 42, 'name' => 'The Signal', 'count_of_issues' => 4]])]);
    app(TitleStore::class)->refresh($series, 'en');
    $totals = app(ProgressTotals::class);
    expect($totals->of($series->refresh()))->toBe($indexed ? 3 : 4)
        ->and($series->listedChildren()->count())->toBe($indexed ? 3 : 0)
        ->and($completed->refresh()->amount)->toBe($indexed ? null : 3)
        ->and($completed->issues_mapped)->toBeFalse();

    $catalog->refresh($series, $order);
    projectLibrary($reader);
    $state = app(LibraryStates::class)->resolveItem($reader, $series->refresh());
    expect($state->watchedEpisodes)->toBe(3)
        ->and($state->nextEpisode?->ref)->toBe('42:4')
        ->and($state->watched)->toBeFalse();
})->with([false, true]);

test('a hole or a missing identity cannot silently map a counter even with the right number of rows', function (array $damage) {
    $reader = legacyReadingSeries(null, 2);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $catalog = app(IssueCatalog::class);
    $catalog->ensure($comic);
    $comic->children()->where('number', 2)->update($damage);

    $capture = app(CaptureIssueReads::class);
    expect(fn () => $capture->execute($reader, $comic))->toThrow(ProviderException::class)
        ->and($reader->mediaStates()->sole()->progress)->toBe(2);

    $catalog->ensure($comic);
    $capture->execute($reader, $comic);
    projectLibrary($reader);
    expect(app(LibraryStates::class)->resolveItem($reader, $comic)->nextEpisode?->ref)->toBe('42:102')
        ->and($comic->listedChildren()->where('number', 2)->sole()->source_id)->toBe('101');
})->with([[['number' => 5]], [['number' => 3]], [['source_id' => null]]]);

test('a shared renumbering keeps each first reading in one set of queries', function () {
    $completed = legacyReadingSeries('completed', null);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $catalog = app(IssueCatalog::class);
    $order = $catalog->index($comic);
    $catalog->refresh($comic, $order);
    $readers = User::factory()->count(40)->create();
    foreach ($readers as $i => $reader) {
        $position = ['user_id' => $reader->id, 'media_item_id' => $comic->id];
        if ($i % 2 === 0) {
            MediaUserState::factory()->create($position + ['progress' => 2, 'status' => $i % 4 === 0 ? 'on_hold' : 'in_progress']);
        } else {
            Play::factory()->create($position + ['outcome' => 'dropped', 'amount' => 3]);
        }
    }

    // Only measure the conversion, before the per-account library projection.
    Event::fake([IssueReadsRestored::class, PlayAmountChanged::class, TitleRefreshed::class]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $catalog->refresh($comic, [new IssueEntry('99', '-1', 'Prelude', 4), ...$order]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $reads = DB::table('undated_issue_reads as reads')->join('media_items as parts', 'parts.id', '=', 'reads.media_item_id')
        ->orderBy('parts.number')->get()->groupBy('user_id');
    expect(count($queries))->toBeLessThan(25)
        ->and($reads->get($completed->id)->pluck('source_id')->all())->toBe(['100', '101', '102', '103'])
        ->and($completed->plays()->sole()->amount)->toBe(4)
        ->and(MediaUserState::query()->where('media_item_id', $comic->id)->where('status', 'on_hold')->whereNull('progress')->count())->toBe(10)
        ->and(MediaUserState::query()->where('media_item_id', $comic->id)->count())->toBe(10);
    foreach ($readers as $i => $reader) {
        $issues = $reads->get($reader->id);
        expect($issues->pluck('source_id')->all())->toBe($i % 2 === 0 ? ['100', '101'] : ['100', '101', '102'])
            ->and($issues->whereNotNull('play_id')->count())->toBe($i % 2 === 0 ? 0 : 3);
    }
    Event::assertDispatchedTimes(IssueReadsRestored::class, 41);
    Event::assertDispatchedTimes(PlayAmountChanged::class, 1);
});

test('a slower refresh takes the previous issue order from the database, including its current length', function () {
    $reader = legacyReadingSeries(null, 2);
    $series = MediaItem::query()->where('type', 'comic')->sole();
    $stale = $series->fresh();
    $catalog = app(IssueCatalog::class);
    $initial = $catalog->index($series);
    $catalog->refresh($series, [...$initial, new IssueEntry('104', '4', 'New', 4)]);
    $catalog->refresh($stale, [new IssueEntry('99', '-1', 'Prelude', 4), ...array_slice($initial, 0, 3)]);

    $totals = app(ProgressTotals::class);
    expect($totals->of($series->refresh()))->toBe(4)
        ->and($totals->of($stale))->toBe(4)
        ->and($series->listedChildren()->count())->toBe(4)
        ->and(app(LibraryStates::class)->resolveItem($reader, $series)->nextEpisode?->ref)->toBe('42:99');

    projectLibrary($reader);
    expect(app(LibraryStates::class)->resolveItem($reader, $series)->nextEpisode?->ref)->toBe('42:99');
});

test('a page fetched for missing dates also confirms an earlier sale on the same page before the skip prompt', function () {
    readingSeries();
    $comic = app(TitleStore::class)->persist('comic', '42', 'en');
    $comic->children()->where('number', 2)->update(['release_date' => now()->addYear()]);
    $url = route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']);
    $this->postJson($url, ['watched_at' => 'now', 'ask_earlier' => true])->assertConflict()->assertJsonPath('meta.earlierIssues', 3);
    $this->postJson($url, ['watched_at' => 'now', 'drop_earlier' => 3])->assertCreated()
        ->assertJsonPath('states.comic:42.skippedEpisodes', 3);
    Http::assertSentCount(3);
});

test('resetting an open legacy counter twice preserves earlier completions and drops', function (bool $discard) {
    $reader = legacyReadingSeries(null, 1);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $position = ['user_id' => $reader->id, 'media_item_id' => $comic->id];
    $finished = Play::factory()->create($position + ['watched_at' => '2020-05-01', 'amount' => 4]);
    $dropped = Play::factory()->dropped()->create($position + ['watched_at' => '2021-05-01', 'amount' => 2]);
    projectLibrary($reader);

    $target = ['type' => 'comic', 'ref' => '42'];
    foreach (range(1, 2) as $attempt) {
        if ($discard) {
            $this->putJson(route('ui.media.status.update', $target), ['status' => null, 'discard_progress' => true])->assertOk();
        } else {
            $this->deleteJson(route('ui.media.plays.destroy', $target))->assertOk();
        }
        projectLibrary($reader);
        expect($reader->plays()->count())->toBe(2)
            ->and($finished->fresh()->issues_mapped)->toBeTrue()
            ->and($dropped->fresh()->prior_attempt)->toBeTrue()
            ->and($reader->plays()->forCurrentAttempt()->exists())->toBeFalse()
            ->and(MediaUserState::query()->where('media_item_id', $comic->id)->exists())->toBeFalse();
    }
})->with([true, false]);
