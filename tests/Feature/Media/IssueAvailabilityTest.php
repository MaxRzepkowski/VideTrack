<?php

use App\Actions\Media\ResolveNowPlaying;
use App\Catalog\Data\IssueEntry;
use App\Catalog\Data\IssuePublication;
use App\Catalog\IssueCatalog;
use App\Catalog\ItemMetadata;
use App\Catalog\MediaItemSummaries;
use App\Catalog\TitleStore;
use App\Library\IssuePreview;
use App\Library\LibraryStates;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

function fakeIssueAvailability(array $page, int $count = 4): User
{
    enableComicsModule();
    $entries = array_map(fn (int $number) => ['id' => 100 + $number, 'issue_number' => (string) $number], range(0, $count - 1));
    Http::fake([
        '*/volume/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'name' => 'The Signal', 'issues' => $entries, 'count_of_issues' => count($entries),
        ]]),
        '*/issues/*' => Http::response($page),
        '*/issue/4000-103/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 103, 'volume' => ['id' => 42],
        ]]),
    ]);
    $reader = User::factory()->create();
    test()->actingAs($reader);

    return $reader;
}

function issueAvailabilityPage(): array
{
    return ['status_code' => 1, 'results' => array_map(fn (int $id): array => [
        'id' => $id, 'volume' => ['id' => 42], 'store_date' => $id === 100 ? '2038-01-01' : '2000-01-01',
    ], range(103, 100))];
}

test('saving an issue after viewing the volume keeps the known dates even when its detail omits them', function (bool $stored) {
    fakeIssueAvailability(issueAvailabilityPage());
    if ($stored) {
        app(TitleStore::class)->persist('comic', '42', 'en');
    }
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))
        ->assertInertia(fn (Assert $page) => $page->where('issuePage.cards.0.releaseDate', '2038-01-01')
            ->where('userStates.comic:42.airedEpisodes', 3)
            ->where('userStates.comic:42.nextEpisode.issueNumber', '1'));
    expect(MediaItem::query()->whereNotNull('release_date')->exists())->toBeFalse();

    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    expect(MediaItem::query()->where('provider_ref', '42:100')->sole()->release_date?->toDateString())->toBe('2038-01-01')
        ->and(MediaItem::query()->where('provider_ref', '42:103')->sole()->release_date?->toDateString())->toBe('2000-01-01');
    Http::assertSentCount(3);
})->with([false, true]);

test('the first skip decision and its confirmation always exclude a future issue zero', function (bool $opened) {
    fakeIssueAvailability(issueAvailabilityPage());
    if ($opened) {
        $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk();
    }
    $url = route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']);
    $this->postJson($url, ['watched_at' => 'now', 'ask_earlier' => true])->assertConflict()->assertJsonPath('meta.earlierIssues', 2);
    expect(Play::query()->exists())->toBeFalse();
    $this->postJson($url, ['watched_at' => 'now', 'drop_earlier' => 2])->assertCreated();
    expect(Play::query()->where('outcome', 'dropped')->count())->toBe(2)
        ->and(Play::query()->whereHas('mediaItem', fn ($query) => $query->where('provider_ref', '42:100'))->exists())->toBeFalse();
    Http::assertSentCount(3);
})->with([false, true]);

test('a direct read without a skip decision does not request any earlier issues', function () {
    fakeIssueAvailability(issueAvailabilityPage());
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])->assertCreated();
    expect(Play::query()->with('mediaItem')->sole()->mediaItem->provider_ref)->toBe('42:103');
    Http::assertSentCount(2);
});

test('a later sale date from the volume supersedes an earlier date on file only on save', function () {
    fakeIssueAvailability(issueAvailabilityPage());
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $first = $volume->children()->where('provider_ref', '42:100')->sole();
    $first->update(['release_date' => '2000-01-01']);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk();
    expect($first->refresh()->release_date->toDateString())->toBe('2000-01-01');

    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now', 'ask_earlier' => true])
        ->assertConflict()->assertJsonPath('meta.earlierIssues', 2);
    expect($first->refresh()->release_date->toDateString())->toBe('2038-01-01');
    Http::assertSentCount(3);
});

test('an unconfirmed earlier range permits only the selected read', function (array $response, array $choice) {
    fakeIssueAvailability($response);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'] + $choice)
        ->assertCreated();
    expect(Play::query()->with('mediaItem')->sole()->mediaItem->provider_ref)->toBe('42:103');
    Http::assertSentCount(3);
})->with([
    'one earlier issue missing' => [['status_code' => 1, 'results' => array_slice(issueAvailabilityPage()['results'], 0, 3)]],
    'rate limit' => [['status_code' => 107]],
])->with([
    'ask' => [['ask_earlier' => true]],
    'prior confirmation' => [['drop_earlier' => 3]],
]);

test('a volume, issue and API preview apply future dates to the active reading without touching stored history', function (bool $again) {
    $reader = fakeIssueAvailability(issueAvailabilityPage());
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    $cycle = null;
    if ($again) {
        Play::factory()->for($reader)->for($issues[3], 'mediaItem')->create();
        $cycle = WatchCycle::factory()->for($reader)->for($volume, 'mediaItem')->create();
    }
    Play::factory()->for($reader)->for($issues[1], 'mediaItem')->create(['watch_cycle_id' => $cycle?->id]);
    Play::factory()->dropped()->for($reader)->for($issues[2], 'mediaItem')->create(['watch_cycle_id' => $cycle?->id]);
    projectLibrary($reader);
    $expectedCycle = $cycle?->number ?? 1;

    foreach ([route('title.details', ['type' => 'comic', 'ref' => 42]), route('issue.details', ['ref' => 42, 'issue' => 103])] as $url) {
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('userStates.comic:42.airedEpisodes', 3)
            ->where('userStates.comic:42.watchedEpisodes', 1)
            ->where('userStates.comic:42.skippedEpisodes', 1)
            ->where('userStates.comic:42.remainingEpisodes', 1)
            ->where('userStates.comic:42.cycle', $expectedCycle)
            ->where('userStates.comic:42.nextEpisode.issueNumber', '3')
            ->where('userStates.issue:42:103.watched', false));
    }
    Sanctum::actingAs($reader, ['read']);
    $response = $this->getJson(route('api.v1.media.show', ['type' => 'comic', 'ref' => 42]))->assertOk()
        ->assertJsonPath('data.state.airedEpisodes', 3)->assertJsonPath('data.state.nextEpisode.issueNumber', '3')
        ->assertJsonPath('data.state.cycle', $expectedCycle);
    if ($cycle !== null) {
        $response->assertJsonPath('data.state.cycleId', $cycle->id);
    }

    expect(MediaItem::query()->whereNotNull('release_date')->exists())->toBeFalse()
        ->and(app(LibraryStates::class)->resolveItem($reader, $volume)->airedEpisodes)->toBe(4)
        ->and(Play::query()->count())->toBe($again ? 3 : 2);
    Http::assertSentCount(3);
})->with([false, true]);

test('future dates outside a cover page survive and a provider failure does not erase the local date', function (bool $failed) {
    $count = 102;
    fakeIssueAvailability($failed ? ['status_code' => 107] : issueAvailabilityPage(), $count);
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $volume->children()->where('number', $count)->update(['release_date' => '2038-02-01']);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.airedEpisodes', $count - ($failed ? 1 : 2))
        ->where('userStates.comic:42.nextEpisode.issueNumber', $failed ? '0' : '1'));
    expect(MediaItem::query()->whereNotNull('release_date')->count())->toBe(1);
    Http::assertSentCount(2);
})->with([true, false]);

test('previewing upcoming issues uses a fixed number of queries as the index grows', function (bool $hasHistory) {
    enableComicsModule();
    $reader = User::factory()->create();
    $volume = MediaItem::factory()->comic()->create(['provider_ref' => '42']);
    $queries = function (int $count) use ($volume, $reader, $hasHistory) {
        $index = array_map(fn (int $id): IssueEntry => new IssueEntry((string) $id, (string) $id, "Part $id", $id - 1), range(1, $count));
        app(IssueCatalog::class)->refresh($volume, $index);
        if ($hasHistory) {
            if (! $reader->plays()->exists()) {
                Play::factory()->for($reader)->for($volume->children()->firstOrFail(), 'mediaItem')->create();
            }
            projectLibrary($reader);
        }
        $preview = array_map(fn (IssueEntry $entry): IssueEntry => new IssueEntry(
            $entry->id, $entry->number, $entry->title, $entry->offset, '2038-01-01',
        ), $index);
        $comic = MediaItemSummaries::summary($volume);
        $states = app(LibraryStates::class);

        $queries = queriesRunBy(function () use ($states, $reader, $comic, $preview) {
            $result = $states->forIssues($reader, $comic, [$comic], $preview);
            expect($result[$comic->key()]->airedEpisodes)->toBe(0);
        });
        if ($hasHistory) {
            // The tracking bell still reads its usual facts. Previewing dates
            // must add no history queries to a normal projected card.
            $normal = queriesRunBy(fn () => $states->resolve($reader, [$comic]));
            $history = fn (QueryExecuted $query): bool => str_contains($query->sql, 'from "plays"');
            expectSameQueries(array_filter($normal, $history), array_filter($queries, $history));
        }

        return $queries;
    };
    expectSameQueries($queries(4), $queries(716));
    Http::assertNothingSent();
})->with([false, true]);

test('the preview can complete a cycle when the only pending issue has not been released', function () {
    $reader = fakeIssueAvailability(issueAvailabilityPage());
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    Play::factory()->for($reader)->for($issues[1], 'mediaItem')->create();
    Play::factory()->dropped()->for($reader)->for($issues[2], 'mediaItem')->create();
    Play::factory()->for($reader)->for($issues[3], 'mediaItem')->create();
    projectLibrary($reader);

    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watched', true)
        ->where('userStates.comic:42.watchedEpisodes', 2)
        ->where('userStates.comic:42.completedCycles', 1)
        ->where('userStates.comic:42.skippedEpisodes', 1)
        ->where('userStates.comic:42.nextEpisode', null)
        ->where('userStates.comic:42.inProgress', false));
    expect(app(LibraryStates::class)->resolveItem($reader, $volume)->watched)->toBeFalse();
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '42']))->assertOk()
        ->assertJsonPath('data.0.completed', true)
        ->assertJsonPath('data.0.watchedEpisodes', 2)
        ->assertJsonPath('data.0.airedEpisodes', 3);
    expect($issues[0]->refresh()->release_date)->toBeNull();
    $this->postJson(route('ui.media.cycles.store', ['type' => 'comic', 'ref' => '42']))->assertCreated()
        ->assertJsonPath('states.comic:42.nextEpisode.ref', '42:101')
        ->assertJsonPath('states.comic:42.completedCycles', 1);
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '42']))->assertOk()
        ->assertJsonPath('data.0.airedEpisodes', 3)->assertJsonPath('data.1.completed', true);
    Http::assertSentCount(2);
});

test('a volume outage keeps locally confirmed future dates on volume and issue pages', function () {
    enableComicsModule();
    $reader = User::factory()->create();
    $volume = MediaItem::factory()->comic()->create(['provider_ref' => '42']);
    app(IssueCatalog::class)->refresh($volume, [
        new IssueEntry('100', '0', 'Prelude', 0, '2038-01-01'),
        new IssueEntry('101', '1', 'Signal', 1, '2000-01-01'),
    ]);
    Http::fake(['*/volume/*' => Http::response(['status_code' => 107])]);
    $this->actingAs($reader);
    foreach ([route('title.details', ['type' => 'comic', 'ref' => 42]), route('issue.details', ['ref' => 42, 'issue' => 101])] as $url) {
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('fromLibrary', true)
            ->where('userStates.comic:42.airedEpisodes', 1)
            ->where('userStates.comic:42.nextEpisode.issueNumber', '1'));
    }
    Http::assertSentCount(2);
});

test('the shelf and next action skip a postponed issue even after an earlier detail was stored', function (bool $lastRead) {
    $reader = fakeIssueAvailability(issueAvailabilityPage());
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    $issues[0]->update(['release_date' => '2000-01-01', 'refreshed_at' => now()]);
    Play::factory()->for($reader)->for($issues[1], 'mediaItem')->create();
    Play::factory()->dropped()->for($reader)->for($issues[2], 'mediaItem')->create();
    if ($lastRead) {
        Play::factory()->for($reader)->for($issues[3], 'mediaItem')->create();
    }
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.nextEpisode', fn ($next) => ($next['ref'] ?? null) === ($lastRead ? null : '42:103')));
    $shelf = app(ResolveNowPlaying::class)->execute($reader);
    expect(array_map(fn ($entry) => $entry->nextPart?->ref, $shelf))->toBe($lastRead ? [] : ['42:103'])
        ->and($issues[0]->refresh()->release_date->toDateString())->toBe('2000-01-01');
    if (! $lastRead) {
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('playing.0.nextPart.ref', '42:103')
            ->where('userStates.comic:42.nextEpisode.ref', '42:103')
            ->where('userStates.comic:42.airedEpisodes', 3)
            ->where('userStates.comic:42.remainingEpisodes', 1)
            ->where('userStates.comic:42.skippedEpisodes', 1));
    }
    Http::assertSentCount(2);

    $response = $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'next_issue' => true]);
    $response->assertStatus($lastRead ? 422 : 201);
    expect($issues[0]->refresh()->release_date->toDateString())->toBe('2038-01-01')
        ->and($issues[0]->plays()->exists())->toBeFalse()
        ->and($issues[3]->plays()->count())->toBe(1)
        ->and(app(ResolveNowPlaying::class)->execute($reader))->toBe([]);
    Http::assertSentCount($lastRead ? 2 : 3);
})->with([false, true]);

test('a newly available issue reopens the same gap on the card, shelf, cycle and next action', function (bool $completed) {
    $page = issueAvailabilityPage();
    $page['results'][3]['store_date'] = '2000-01-01';
    $reader = fakeIssueAvailability($page);
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    $issues[0]->update(['release_date' => '2038-01-01', 'refreshed_at' => now()]);
    Play::factory()->for($reader)->for($issues[1], 'mediaItem')->create();
    if ($completed) {
        Play::factory()->dropped()->for($reader)->for($issues[2], 'mediaItem')->create();
        Play::factory()->for($reader)->for($issues[3], 'mediaItem')->create();
    }
    projectLibrary($reader);
    $before = app(LibraryStates::class)->resolveItem($reader, $volume);
    expect($before->nextEpisode?->ref)->toBe($completed ? null : '42:102')
        ->and($before->watched)->toBe($completed);

    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('userStates.comic:42.nextEpisode.ref', '42:100')
            ->where('userStates.comic:42.watched', false)
            ->where('userStates.comic:42.airedEpisodes', 4)
            ->where('readingEntry.nextPart.ref', '42:100')
            ->where('userStates.comic:42.watchedEpisodes', $completed ? 2 : 1)
            ->where('userStates.comic:42.skippedEpisodes', $completed ? 1 : 0)
            ->where('userStates.issue:42:100.watched', false)
            ->where('userStates.issue:42:101.watched', true));
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '42']))->assertOk()
        ->assertJsonPath('data.0.completed', false)
        ->assertJsonPath('data.0.airedEpisodes', 4)
        ->assertJsonPath('data.0.watchedEpisodes', $completed ? 2 : 1);
    $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.nextPart.ref', '42:100')->where('playing.0.nextPart.releaseDate', '2000-01-01')
        ->where('userStates.comic:42.nextEpisode.ref', '42:100')
        ->where('userStates.comic:42.airedEpisodes', 4));
    expect($issues[0]->refresh()->release_date->toDateString())->toBe('2038-01-01');
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'release', 'next_issue' => true])
        ->assertCreated();
    expect($issues[0]->plays()->sole()->watched_at->toDateString())->toBe('2000-01-01')
        ->and($issues[1]->plays()->count())->toBe(1);
    Http::assertSentCount(2);
})->with([false, true]);

test('a date change on an issue page updates every reading cycle before the next write', function (bool $earlier) {
    $previous = $earlier ? '2038-01-01' : '2000-01-01';
    $updated = $earlier ? '2000-01-01' : '2038-01-01';
    $page = issueAvailabilityPage();
    $page['results'][3]['store_date'] = $updated;
    $reader = fakeIssueAvailability($page, 2);
    Http::fake(['*/issue/4000-100/*' => Http::response(['status_code' => 1, 'results' => $page['results'][3]])]);
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    $issues[0]->update(['release_date' => $previous, 'refreshed_at' => now()]);
    $cycle = WatchCycle::factory()->for($reader)->for($volume, 'mediaItem')->create();
    foreach ([null, $cycle->id] as $cycleId) {
        Play::factory()->for($reader)->for($issues[1], 'mediaItem')->create(['watch_cycle_id' => $cycleId]);
    }
    projectLibrary($reader);
    $states = app(LibraryStates::class);
    expect($states->resolveItem($reader, $volume)->completedCycles)->toBe($earlier ? 2 : 0);

    $this->get(route('issue.details', ['ref' => 42, 'issue' => 100]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('userStates.comic:42.watched', ! $earlier)
            ->where('userStates.comic:42.completedCycles', $earlier ? 0 : 2));
    $this->getJson(route('ui.media.cycles.index', ['type' => 'comic', 'ref' => '42']))->assertOk()
        ->assertJsonPath('data.0.completed', ! $earlier)->assertJsonPath('data.1.completed', ! $earlier);
    $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('playing', $earlier ? 1 : 0)
        ->when($earlier, fn (Assert $page) => $page->where('userStates.comic:42.completedCycles', 0)
            ->where('playing.0.nextPart.ref', '42:100')));
    Http::assertSentCount(2);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.completedCycles', $earlier ? 0 : 2));
    expect($issues[0]->refresh()->release_date->toDateString())->toBe($previous);
    app(IssueCatalog::class)->applyKnown($volume);
    expect($states->resolveItem($reader, $volume)->completedCycles)->toBe($earlier ? 0 : 2)
        ->and($reader->plays()->count())->toBe(2);
    Http::assertSentCount(3);
})->with([false, true]);

test('equal release counts keep reads and skips on their own issues across readers', function (string $outcome) {
    $page = issueAvailabilityPage();
    $page['results'][3]['store_date'] = '2000-01-01';
    $page['results'][2]['store_date'] = '2038-01-01';
    $reader = fakeIssueAvailability($page);
    $other = User::factory()->create();
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    $issues[0]->update(['release_date' => '2038-01-01', 'refreshed_at' => now()]);
    foreach ([$reader, $other] as $user) {
        Play::factory()->for($user)->for($issues[1], 'mediaItem')->create();
        Play::factory()->dropped()->for($user)->for($issues[2], 'mediaItem')->create();
        Play::factory()->for($user)->for($issues[3], 'mediaItem')->create();
    }
    Play::factory()->for($other)->for($issues[0], 'mediaItem')->create(['outcome' => $outcome]);
    projectEveryLibrary();

    $url = route('title.details', ['type' => 'comic', 'ref' => 42]);
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watchedEpisodes', 1)->where('userStates.comic:42.skippedEpisodes', 1)
        ->where('userStates.comic:42.airedEpisodes', 3)->where('userStates.comic:42.nextEpisode.ref', '42:100'));
    $this->actingAs($other)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.watchedEpisodes', $outcome === 'completed' ? 2 : 1)
        ->where('userStates.comic:42.skippedEpisodes', $outcome === 'completed' ? 1 : 2)
        ->where('userStates.comic:42.watched', true)->where('userStates.comic:42.nextEpisode', null));
    $shelf = app(ResolveNowPlaying::class);
    expect($shelf->execute($reader)[0]->nextPart->ref)->toBe('42:100')
        ->and($shelf->execute($other))->toBe([]);
    Http::assertSentCount(2);
})->with(['completed', 'dropped']);

test('changed dates on several rereads need one batch of history queries', function () {
    enableComicsModule();
    $reader = User::factory()->create();
    $series = $known = [];
    foreach (range(1, 4) as $ref) {
        $volume = MediaItem::factory()->comic()->create(['provider_ref' => (string) $ref, 'metadata' => ['issues' => 2]]);
        app(IssueCatalog::class)->refresh($volume, [
            new IssueEntry($ref.'00', '0', 'Prelude', 0, '2038-01-01'),
            new IssueEntry($ref.'01', '1', 'Signal', 1, '2000-01-01'),
        ]);
        $issue = $volume->children()->where('number', 2)->sole();
        $cycle = WatchCycle::factory()->for($reader)->for($volume, 'mediaItem')->create();
        foreach ([null, $cycle->id] as $cycleId) {
            Play::factory()->for($reader)->for($issue, 'mediaItem')->create(['watch_cycle_id' => $cycleId]);
        }
        $series[$volume->id] = $volume;
        $known[$volume->id] = [$ref.':'.$ref.'00' => new IssuePublication('2000-01-01', null, null)];
    }
    projectLibrary($reader);
    $measure = function (int $count) use ($series, $known, $reader) {
        $roots = array_slice($series, 0, $count, true);
        $rows = app(IssuePreview::class)->many($reader, $roots, array_intersect_key($known, $roots), today());
        expect($rows)->toHaveCount($count);
        foreach ($rows as $row) {
            expect($row->completedCycles)->toBe(0)->and($row->next?->issueNumber)->toBe('0');
        }
    };
    $queries = queriesRunBy(fn () => $measure(4));
    expectSameQueries(queriesRunBy(fn () => $measure(1)), $queries);
    // The projected rows already include every issue id. Only undated
    // readings and cycle outcomes are still needed, in one batch each.
    expect($queries)->toHaveCount(3);
    Http::assertNothingSent();
});

test('a later cover date alone cannot postpone an issue with a confirmed local date of sale', function () {
    $page = issueAvailabilityPage();
    unset($page['results'][3]['store_date']);
    $page['results'][3]['cover_date'] = '2038-01-01';
    $reader = fakeIssueAvailability($page);
    $volume = app(TitleStore::class)->persist('comic', '42', 'en');
    $issues = $volume->children()->get();
    $issues[0]->update([
        'metadata' => ['issueNumber' => '0', 'saleDate' => '2000-01-01'],
        'release_date' => '2000-01-01', 'refreshed_at' => now(),
    ]);
    Play::factory()->for($reader)->for($issues[1], 'mediaItem')->create();
    projectLibrary($reader);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))
        ->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.nextEpisode.ref', '42:100'));
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.nextPart.ref', '42:100')->where('playing.0.nextPart.releaseDate', '2000-01-01'));
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'release', 'next_issue' => true])
        ->assertCreated();
    $first = $issues[0]->refresh();
    expect(ItemMetadata::issuePublication($first)->saleDate)->toBe('2000-01-01')
        ->and(ItemMetadata::issuePublication($first)->coverDate)->toBe('2038-01-01')
        ->and($first->release_date->toDateString())->toBe('2000-01-01')
        ->and($first->plays()->sole()->watched_at->toDateString())->toBe('2000-01-01');
    Http::assertSentCount(2);
});

test('a first jump asks about a newly available earlier issue even if both details were already saved', function () {
    $cards = issueAvailabilityPage();
    $cards['results'][3]['store_date'] = '2000-01-01';
    fakeIssueAvailability($cards);
    $series = app(TitleStore::class)->persist('comic', '42', 'en');
    $first = $series->children()->where('provider_ref', '42:100')->sole();
    $first->update(['release_date' => '2038-01-01', 'metadata' => ['saleDate' => '2038-01-01', 'issueNumber' => '0'], 'refreshed_at' => now()->subDay()]);
    $series->children()->where('provider_ref', '42:101')->update(['refreshed_at' => now()->subDay()]);

    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk();
    expect($first->refresh()->release_date->toDateString())->toBe('2038-01-01');
    $url = route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:101']);
    $this->postJson($url, ['watched_at' => 'now', 'ask_earlier' => true])->assertConflict()->assertJsonPath('meta.earlierIssues', 1);
    expect($first->refresh()->release_date->toDateString())->toBe('2000-01-01')
        ->and(Play::query()->exists())->toBeFalse();

    $this->postJson($url, ['watched_at' => 'now', 'drop_earlier' => 1])->assertCreated();
    expect(Play::query()->where('outcome', 'dropped')->sole()->media_item_id)->toBe($first->id);
    Http::assertSentCount(2);
});

test('the first gap follows the newly displayed order before the scheduled refresh', function (bool $replace, int $ttl) {
    $reader = fakeIssueAvailability(issueAvailabilityPage());
    config(['tracker.comicvine.cache.details' => $ttl]);
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => $replace ? 4 : 3]]);
    $order = [
        new IssueEntry('100', '0', 'Prelude', 0, '2038-01-01'),
        new IssueEntry('101', '1', 'A', 1),
        new IssueEntry('102', '2', 'B', 2),
    ];
    if ($replace) {
        $order[] = new IssueEntry('999', '3', 'Old', 3);
    }
    app(IssueCatalog::class)->refresh($series, $order);
    foreach ($series->children as $part) {
        if (in_array($part->source_id, ['101', '102'], true)) {
            Play::factory()->for($reader)->for($part, 'mediaItem')->create();
        }
    }
    $series->children()->update(['refreshed_at' => now()]);
    projectLibrary($reader);
    $target = ['type' => 'comic', 'ref' => '42'];
    Sanctum::actingAs($reader, ['read', 'write']);
    $this->getJson(route('api.v1.media.show', $target))->assertOk()
        ->assertJsonPath('data.state.watchedEpisodes', 2)
        ->assertJsonPath('data.state.airedEpisodes', 3)
        ->assertJsonPath('data.state.nextEpisode.ref', '42:103');
    app()->forgetScopedInstances();
    $this->actingAs($reader, 'web')->get(route('title.details', $target))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('readingEntry.nextPart.ref', '42:103')
        ->where('userStates.comic:42.watchedEpisodes', 2)
        ->where('userStates.comic:42.airedEpisodes', 3)
        ->where('userStates.comic:42.nextEpisode.ref', '42:103'));
    expect($series->children()->where('source_id', '103')->exists())->toBeFalse();
    app()->forgetScopedInstances();
    $this->postJson(route('ui.media.plays.store', $target), ['next_issue' => true, 'watched_at' => 'now'])->assertCreated();
    expect($series->listedChildren()->where('source_id', '103')->sole()->plays()->count())->toBe(1)
        ->and($reader->plays()->count())->toBe(3);
})->with([true, false])->with([0, 3600]);

test('a corrected printed number keeps the same next issue on the card, shelf and save', function () {
    $reader = fakeIssueAvailability(issueAvailabilityPage());
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    app(IssueCatalog::class)->refresh($series, [
        new IssueEntry('100', '0', 'Prelude', 0, '2038-01-01'),
        new IssueEntry('101', '1', 'A', 1),
        new IssueEntry('102', '2', 'B', 2),
        new IssueEntry('103', '3A', 'C', 3),
    ]);
    foreach ($series->children()->whereIn('source_id', ['101', '102'])->get() as $part) {
        Play::factory()->for($reader)->for($part, 'mediaItem')->create();
    }
    projectLibrary($reader);
    $last = $series->children()->where('source_id', '103')->sole();
    $target = ['type' => 'comic', 'ref' => '42'];
    $this->get(route('title.details', $target))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('readingEntry.nextPart.extra.issueNumber', '3')
        ->where('userStates.comic:42.nextEpisode.issueNumber', '3'));
    expect(ItemMetadata::issueNumber($last->refresh()))->toBe('3A');
    app()->forgetScopedInstances();
    $this->postJson(route('ui.media.plays.store', $target), ['next_issue' => true, 'watched_at' => 'now'])->assertCreated();
    expect(ItemMetadata::issueNumber($last->refresh()))->toBe('3')
        ->and($last->plays()->count())->toBe(1);
});
