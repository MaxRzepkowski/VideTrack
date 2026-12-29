<?php

use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00'));
    enableComicsModule();
});

function storedComicWithIssues(int $count = 3): MediaItem
{
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '47', 'metadata' => ['issues' => $count]]);
    $index = [];
    foreach (range(0, $count - 1) as $offset) {
        $number = $offset === 1 ? '1A' : (string) $offset;
        $index[] = new IssueEntry((string) (11 + $offset), $number, 'Issue '.$number, $offset);
    }

    app(IssueCatalog::class)->refresh($comic, $index);

    return $comic;
}

test('a saved issue stays readable during an outage without sharing a reader’s history', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 102])]);
    $reader = User::factory()->create();
    $comic = storedComicWithIssues();
    $issue = $comic->children()->where('source_id', '12')->sole();
    $issue->update([
        'release_date' => '2025-01-08', 'refreshed_at' => now(),
        'metadata' => [
            'issueNumber' => '1A', 'coverDate' => '2025-02-01', 'saleDate' => '2025-01-08',
            'modules' => ['private' => 'hidden'],
        ],
    ]);
    Play::factory()->for($reader)->for($issue, 'mediaItem')->create(['outcome' => 'completed', 'watched_at' => '2025-03-01']);
    projectLibrary($reader);
    $url = route('issue.details', ['ref' => 47, 'issue' => 12]);
    $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('media/IssueDetails')->where('fromLibrary', true)->where('removedAtSource', false)
        ->where('comic.ref', '47')->where('issue.ref', '47:12')->where('issue.extra.issueNumber', '1A')
        ->where('issue.extra.credits.issueNumber', '1A')->where('issue.extra.credits.coverDate', '2025-02-01')
        ->where('issue.extra.credits.saleDate', '2025-01-08')->has('issue.extra.credits.characters', 0)
        ->missing('issue.extra.modules')->missing('issue.extra.showTitle')
        ->where('previous.number', '0')->where('next.number', '2')
        ->where('userStates.comic:47.progress', 1)->where('userStates.issue:47:12.watched', true));
    Http::assertSentCount(1);
    $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:47.progress', null)->where('userStates.issue:47:12.watched', false));
    expect(Play::query()->count())->toBe(1)
        ->and($issue->fresh()->getRawOriginal())->toBe($issue->getRawOriginal());
});

test('a withdrawn issue opens from history without inventing neighbours or returning to the series', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 101])]);
    $comic = storedComicWithIssues();
    $issue = $comic->children()->where('source_id', '12')->sole();
    $issue->update(['gone_at' => now()]);

    $this->actingAs(User::factory()->create())->get(route('issue.details', ['ref' => 47, 'issue' => 12]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('fromLibrary', true)->where('removedAtSource', true)
        ->where('previous', null)->where('next', null)->where('issue.ref', '47:12'));
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 47]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('fromLibrary', true)->where('removedAtSource', true)
        ->has('issuePage.cards', 2)->where('issuePage.cards.0.ref', '47:11')->where('issuePage.cards.1.ref', '47:13')
        ->missing('userStates.issue:47:12'));
    expect($issue->fresh()->gone_at)->not->toBeNull();
});

test('a state-only reload clears a late issue on both pages when progress is removed during an outage', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 102])]);
    $reader = User::factory()->create();
    $comic = storedComicWithIssues(21);
    $issue = $comic->children()->where('source_id', '31')->sole();
    Play::factory()->for($reader)->for($issue, 'mediaItem')->create(['outcome' => 'completed', 'watched_at' => '2025-03-01']);
    projectLibrary($reader);
    $params = ['type' => 'comic', 'ref' => 47];
    $this->actingAs($reader)->get(route('title.details', $params + ['page' => 2]))->assertOk();
    $reload = function (bool $read) use ($params) {
        foreach ([
            'media/ComicDetails' => route('title.details', $params + ['page' => 2]),
            'media/IssueDetails' => route('issue.details', ['ref' => 47, 'issue' => 31]),
        ] as $component => $url) {
            $response = deferredProp($url, $component, 'userStates')->assertOk()->assertJsonMissingPath('props.issuePage')
                ->assertJsonPath('props.userStates.comic:47.progress', $read ? 1 : null)
                ->assertJsonPath('props.userStates.issue:47:31.watched', $read)
                ->assertJsonMissingPath('props.userStates.issue:47:12');
            // Only the shelf's next issue can be needed outside this page.
            if ($read) {
                $response->assertJsonPath('props.userStates.issue:47:11.watched', false);
            } else {
                $response->assertJsonMissingPath('props.userStates.issue:47:11');
            }
        }
    };

    $reload(true);
    $this->deleteJson(route('ui.media.plays.destroy', $params))->assertOk();
    $reload(false);
    expect(Play::query()->exists())->toBeFalse();
});

test('a missing index does not claim that a saved issue was removed', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => [
        'id' => 47, 'name' => 'New title', 'count_of_issues' => 3, 'issues' => [],
    ]])]);
    $comic = storedComicWithIssues();
    $this->actingAs(User::factory()->create())->get(route('issue.details', ['ref' => 47, 'issue' => 12]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('fromLibrary', true)->where('removedAtSource', false)
        ->where('issue.ref', '47:12')->where('previous.id', '11')->where('next.id', '13'));
    Http::assertSentCount(1);
    expect($comic->listedChildren()->count())->toBe(3);
});

test('a failed lookup never substitutes an issue from another series', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 101])]);
    storedComicWithIssues();
    $this->actingAs(User::factory()->create())
        ->get(route('issue.details', ['ref' => 48, 'issue' => 12]))->assertNotFound();
    $this->get(route('issue.details', ['ref' => 47, 'issue' => str_repeat('1', 100)]))->assertNotFound();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => str_repeat('1', 101)]))->assertNotFound();
    Http::assertSentCount(1);
    expect(MediaItem::query()->count())->toBe(4);
});

test('the offline series only sends the selected page and keeps printed numbers independent of positions', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 102])]);
    $comic = storedComicWithIssues(21);
    $comic->children()->where('source_id', '31')->sole()->update([
        'poster_path' => 'https://example.test/cover.jpg', 'release_date' => '2024-01-03',
        'metadata' => ['issueNumber' => '20', 'coverDate' => '2024-02-01'],
    ]);
    $params = ['type' => 'comic', 'ref' => 47];
    $this->actingAs(User::factory()->create())->get(route('title.details', $params + ['part' => 31]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('fromLibrary', true)->has('comic.children', 0)->where('comic.extra.issues', 21)
        ->where('issuePage.page', 2)->where('issuePage.pages', 2)->where('issuePage.selected', '47:31')
        ->has('issuePage.cards', 1)->where('issuePage.cards.0.extra.issueNumber', '20')
        ->where('issuePage.cards.0.extra.coverDate', '2024-02-01')->where('issuePage.cards.0.releaseDate', '2024-01-03')
        ->where('issuePage.cards.0.posterPath', 'https://example.test/cover.jpg')
        ->has('userStates.issue:47:31')->missing('userStates.issue:47:11'));
    Http::assertSentCount(1);
    $this->get(route('title.details', $params + ['number' => '#1a']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issuePage.selected', '47:12')->where('issuePage.cards.0.extra.issueNumber', '0'));
    expect(MediaItem::query()->count())->toBe(22)->and(Play::query()->exists())->toBeFalse();
});

test('an incomplete provider index uses only a complete local order', function (int $total, bool $complete) {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => [
        'id' => 47, 'name' => 'New title', 'count_of_issues' => $total, 'issues' => [],
    ]])]);
    storedComicWithIssues();
    $response = $this->actingAs(User::factory()->create())
        ->get(route('title.details', ['type' => 'comic', 'ref' => 47, 'number' => '0']))->assertOk();
    $response->assertInertia(fn (Assert $page) => $page
        ->where('fromLibrary', false)->where('comic.title', 'New title'));
    if ($complete) {
        $response->assertInertia(fn (Assert $page) => $page->has('issuePage.cards', 3)->where('issuePage.selected', '47:11'));
    } else {
        $response->assertInertia(fn (Assert $page) => $page->where('issuePage', null));
    }
    Http::assertSentCount(1);
})->with([[3, true], [4, false]]);

test('a bad jump link neither coerces arrays nor truncates a printed number to another issue', function () {
    Http::fake(['*/volume/*' => Http::response(['status_code' => 102])]);
    $comic = storedComicWithIssues(21);
    $long = str_repeat('a', IssueEntry::MAX_NUMBER_LENGTH);
    $comic->children()->where('source_id', '31')->sole()->update(['metadata' => ['issueNumber' => $long]]);
    $this->actingAs(User::factory()->create());
    $params = ['type' => 'comic', 'ref' => 47];
    foreach ([
        ['page' => ['2'], 'number' => ['20'], 'part' => ['31']],
        ['page' => '-3', 'number' => $long.'b', 'part' => '31.0'],
        ['page' => '2x', 'part' => str_repeat('1', 101)],
    ] as $query) {
        $this->get(route('title.details', $params + $query))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('issuePage.page', 1)->where('issuePage.selected', null)->where('issuePage.missing', false));
    }
    $this->get(route('title.details', $params + ['number' => $long]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issuePage.page', 2)->where('issuePage.selected', '47:31'));
});

test('the same future batch counts as unreleased on both pages before the first write', function () {
    $entries = $rows = [];
    foreach (range(1, 21) as $id) {
        $entries[] = ['id' => $id, 'issue_number' => (string) $id];
        $rows[] = ['id' => $id, 'volume' => ['id' => 47], 'cover_date' => '2028-01-01'];
    }
    Http::fake([
        '*/volume/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 47, 'name' => 'New title', 'count_of_issues' => 21, 'issues' => $entries,
        ]]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => $rows]),
        '*/issue/*' => Http::response(['status_code' => 1, 'results' => $rows[20]]),
    ]);
    $this->actingAs(User::factory()->create());
    foreach ([1 => 20, 2 => 1] as $number => $size) {
        $this->get(route('title.details', ['type' => 'comic', 'ref' => 47, 'page' => $number]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('issuePage.page', $number)->has('issuePage.cards', $size)
            ->where('userStates.comic:47.airedEpisodes', 0)->where('userStates.comic:47.nextEpisode', null));
    }
    Http::assertSentCount(2);
    $this->get(route('issue.details', ['ref' => 47, 'issue' => 21]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('fromLibrary', false)->where('removedAtSource', false)
        ->where('previous.number', '20')->where('next', null)
        ->where('userStates.comic:47.airedEpisodes', 0)->where('userStates.comic:47.nextEpisode', null));
    Http::assertSentCount(3);
    expect(MediaItem::query()->exists())->toBeFalse();
});
