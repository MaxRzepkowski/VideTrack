<?php

use App\Catalog\ProviderException;
use App\Catalog\Providers\ComicVine\ComicVineClient;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use App\Catalog\TitleStore;
use App\Library\Events\PlayRecorded;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function volumeWithIssues(array $issues): array
{
    return ['status_code' => 1, 'results' => [
        'id' => 42, 'name' => 'The Signal', 'publisher' => ['name' => 'Press'],
        'count_of_issues' => count($issues), 'issues' => $issues,
    ]];
}

test('the issue page requires the module', function () {
    $this->actingAs(User::factory()->create())->get(route('issue.details', ['ref' => 42, 'issue' => 99]))->assertNotFound();
    Http::assertNothingSent();
});

test('a late number opens one range and a separate issue, reusing both answers across accounts', function () {
    enableComicsModule();
    $entries = array_map(fn (int $number) => [
        'id' => 1000 + $number, 'issue_number' => (string) $number, 'name' => 'Part '.$number,
    ], range(0, 715));
    $entries[617]['issue_number'] = '616a';
    $entries[616]['name'] = null;
    $issue = [
        'id' => 1500, 'volume' => ['id' => 42], 'image' => ['medium_url' => 'https://example.test/500.jpg'],
        'cover_date' => '1993-10-31', 'store_date' => '1993-08-19',
        'description' => '<p>Signal &amp; noise</p>',
        'person_credits' => [['id' => 81, 'name' => 'A', 'role' => 'writer, penciler'], ['name' => 'B'], []],
        'character_credits' => [['name' => 'Echo', 'site_detail_url' => 'javascript:alert(1)'], []],
        'story_arc_credits' => [['name' => 'Waves']],
        'associated_images' => [
            ['original_url' => 'https://example.test/cover.jpg', 'image_tags' => 'All Images,Covers'],
            ['original_url' => 'https://example.test/art.jpg'], [],
        ],
        'site_detail_url' => 'https://example.test/issue',
    ];
    Http::fake([
        '*/volume/4050-42/*' => Http::response(volumeWithIssues($entries)),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 1501, 'volume' => ['id' => 43], 'image' => $issue['image']], $issue,
        ]]),
        '*/issue/4000-1500/*' => Http::response(['status_code' => 1, 'results' => $issue]),
    ]);

    $this->actingAs(User::factory()->create())->get(route('title.details', ['type' => 'comic', 'ref' => 42, 'number' => '#500']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('media/ComicDetails')
            ->where('issuePage.page', 26)->where('issuePage.pages', 36)->where('issuePage.selected', '42:1500')
            ->has('issuePage.cards', 20)->where('issuePage.cards.0.extra.issueNumber', '500')
            ->where('issuePage.cards.0.posterPath', 'https://example.test/500.jpg')
            ->where('issuePage.cards.0.releaseDate', '1993-08-19')
            ->where('issuePage.cards.1.posterPath', null));
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => ($request['filter'] ?? null) === 'volume:42' && (int) $request['offset'] === 500);

    $this->get(route('issue.details', ['ref' => 42, 'issue' => 1500]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('media/IssueDetails')
        ->where('previous.number', '499')->where('next.number', '501')
        ->where('issue.extra.coverDate', '1993-10-31')->where('issue.releaseDate', '1993-08-19')
        ->where('issue.overview', 'Signal & noise')
        ->where('issue.extra.credits.roles.writer.0.ref', '81')->where('issue.extra.credits.roles.penciler.0.name', 'A')
        ->where('issue.extra.credits.characters.0.url', null)->where('issue.extra.credits.arcs.0.name', 'Waves')
        ->has('issue.posters', 1)->has('issue.backdrops', 1));
    $this->actingAs(User::factory()->create())->get(route('title.details', ['type' => 'comic', 'ref' => 42, 'part' => '1500']))->assertOk();
    $this->get(route('issue.details', ['ref' => 42, 'issue' => 1500]))->assertOk();
    $this->get(route('issue.details', ['ref' => 42, 'issue' => 9999]))->assertNotFound();
    Http::assertSentCount(3);
    expect(MediaItem::query()->count())->toBe(0);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42, 'number' => '616A']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issuePage.selected', '42:1617')->where('issuePage.cards.16.title', '#616'));
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42, 'page' => '9999']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issuePage.page', 36)->has('issuePage.cards', 16));
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:1500']), ['watched_at' => 'release'])->assertCreated();
    expect(Play::query()->sole()->watched_at->toDateString())->toBe('1993-08-19');
});

test('a failed image list keeps the printed order, duplicate numbers, and zero', function () {
    enableComicsModule();
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues([
            ['id' => 4, 'issue_number' => '10'], ['id' => 3, 'issue_number' => '2'],
            ['id' => 2, 'issue_number' => '2'], ['id' => 1, 'issue_number' => '0'],
        ])),
        '*/issues/*' => Http::response(['status_code' => 107]),
    ]);
    $this->actingAs(User::factory()->create())->get(route('title.details', ['type' => 'comic', 'ref' => 42, 'number' => 'foo']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issuePage.missing', true)->where('issuePage.cards.0.extra.issueNumber', '0')
        ->where('issuePage.cards.1.ref', '42:2')->where('issuePage.cards.2.ref', '42:3')
        ->where('issuePage.cards.3.title', '#10'));
    Http::assertSentCount(2);
});

test('an incomplete index cannot assign numbers or spend requests on covers', function (array $issues) {
    enableComicsModule();
    $answer = volumeWithIssues($issues);
    $answer['results']['count_of_issues'] = 2;
    Http::fake(['*/volume/*' => Http::response($answer)]);
    $this->actingAs(User::factory()->create())->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('comic.extra.issues', 2)->where('issuePage', null));
    Http::assertSentCount(1);
})->with([
    'partial' => [[['id' => 1, 'issue_number' => '2']]],
    'duplicate' => [[['id' => 1, 'issue_number' => '2'], ['id' => 1, 'issue_number' => '1']]],
]);

test('an issue cannot come from another volume', function () {
    enableComicsModule();
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues([['id' => 8, 'issue_number' => '5']])),
        '*/issue/*' => Http::response(['status_code' => 1, 'results' => ['volume' => ['id' => 43], 'id' => 8]]),
    ]);
    $provider = app(ComicVineProvider::class);
    $provider->details('issue', '42:8', 'en');
})->throws(ProviderException::class);

function fakeReadingVolume(): void
{
    enableComicsModule();
    $entries = [['id' => 80, 'issue_number' => '0'], ['id' => 90, 'issue_number' => '1'], ['id' => 99, 'issue_number' => '500']];
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues($entries)),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => array_map(
            fn (array $entry) => $entry + ['volume' => ['id' => 42]], $entries,
        )]),
        '*/issue/*' => function (Request $request) {
            preg_match('/4000-(\d+)/', $request->url(), $ids);

            return Http::response(['status_code' => 1, 'results' => ['volume' => ['id' => 42], 'id' => (int) $ids[1]]]);
        },
    ]);
}

test('the history card identifies a dated issue by series and printed number', function () {
    fakeReadingVolume();
    $viewer = User::factory()->create();
    $this->actingAs($viewer)->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), ['watched_at' => '2025-03-01'])->assertCreated();
    $this->get(route('users.history', ['user' => $viewer]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('entries', 1)
        ->where('entries.0.media.ref', '42:99')
        ->where('entries.0.media.extra.issueNumber', '500')
        ->where('entries.0.media.extra.showTitle', 'The Signal')
        ->where('entries.0.day', '2025-03-01'));
});

test('marking one issue stores the selected number alone and keeps separate ratings and favorites', function () {
    fakeReadingVolume();
    $viewer = User::factory()->create();
    $this->actingAs($viewer);
    $this->putJson(route('ui.media.rating.update', ['type' => 'issue', 'ref' => '42:99']), ['rating' => 8])->assertOk();
    $this->putJson(route('ui.media.favorite.update', ['type' => 'issue', 'ref' => '42:99']), ['favorite' => true])->assertOk();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), ['watched_at' => 'now'])->assertCreated();
    expect(MediaItem::query()->count())->toBe(4)
        ->and(Play::query()->count())->toBe(1);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.progress', 1)->where('userStates.comic:42.rating', null)
        ->where('userStates.issue:42:99.rating', 8)->where('userStates.issue:42:99.favorite', true)
        ->where('userStates.issue:42:99.watched', true)->where('userStates.issue:42:80.watched', false));
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), ['watched_at' => 'now'])->assertCreated();
    $this->get(route('issue.details', ['ref' => 42, 'issue' => 99]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.progress', 1)->where('userStates.issue:42:99.plays', 2));
    $this->actingAs(User::factory()->create())->get(route('issue.details', ['ref' => 42, 'issue' => 99]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.issue:42:99.watched', false)->where('userStates.comic:42.progress', null));
});

test('the first numbers from a counter survive a gap, a drop and undoing a later read', function () {
    fakeReadingVolume();
    $this->actingAs(User::factory()->create());
    $this->putJson(route('ui.media.progress.update', ['type' => 'comic', 'ref' => '42']), ['set' => 1])->assertOk();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.issue:42:80.watched', true)->where('userStates.issue:42:80.plays', 0)
        ->where('userStates.issue:42:90.watched', false));
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), ['watched_at' => '2025-03-01'])->assertCreated();
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => 'dropped'])->assertOk();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.droppedAmount', 2)->where('userStates.issue:42:80.watched', true)
        ->where('userStates.issue:42:90.watched', false)->where('userStates.issue:42:99.watched', true));
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null])->assertOk();
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:99']))->assertOk();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.progress', 1)->where('userStates.issue:42:80.watched', true)
        ->where('userStates.issue:42:99.watched', false));
});

test('finishing the last gap completes the series and deleting that read reopens it', function () {
    fakeReadingVolume();
    $this->actingAs(User::factory()->create());
    foreach ([80, 99, 90] as $id) {
        $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => "42:$id"]), ['watched_at' => 'now'])->assertCreated();
    }
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watched', true));
    $id = MediaItem::query()->where('provider_ref', '42:90')->firstOrFail()->id;
    $read = Play::query()->where('media_item_id', $id)->firstOrFail();
    $this->deleteJson(route('ui.plays.destroy', ['play' => $read]))->assertOk();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.progress', 2)->where('userStates.comic:42.watched', false)
        ->where('userStates.issue:42:90.watched', false));
});

test('the next issue shortcut uses reading order and never treats the volume as a single read', function () {
    fakeReadingVolume();
    $this->actingAs(User::factory()->create());
    foreach (['0', '1', '500'] as $position => $number) {
        $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.nextEpisode.issueNumber', $number));
        $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'next_issue' => true])->assertCreated();
        expect(Play::query()->whereHas('mediaItem', fn ($query) => $query->where('type', 'issue'))->count())->toBe($position + 1);
    }
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.nextEpisode', null));
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'next_issue' => true])->assertUnprocessable();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), ['watched_at' => 'now', 'next_issue' => true])->assertUnprocessable();
});

test('the first gap waits for a decision, then earlier drops remain separate from dated reads', function (bool $drop) {
    fakeReadingVolume();
    $this->actingAs(User::factory()->create());
    $read = ['watched_at' => '2025-03-01'];
    $url = route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:90']);
    $this->postJson($url, $read + ['ask_earlier' => true])->assertConflict()->assertJsonPath('meta.earlierIssues', 1);
    expect(Play::query()->count())->toBe(0);
    $this->postJson($url, $read + ($drop ? ['drop_earlier' => 1] : []))->assertCreated();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.nextEpisode.issueNumber', $drop ? '500' : '0')
        ->where('userStates.comic:42.progress', 1)
        ->where('userStates.issue:42:80.status', $drop ? 'dropped' : null)
        ->where('userStates.issue:42:80.plays', 0)
        ->where('userStates.issue:42:80.watched', false)
        ->where('userStates.issue:42:90.watched', true));
    expect(Play::query()->where('outcome', 'completed')->count())->toBe(1)
        ->and(Play::query()->where('outcome', 'dropped')->count())->toBe($drop ? 1 : 0);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), $read + ['ask_earlier' => true])->assertCreated();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.issue:42:80.status', $drop ? 'dropped' : null)
        ->where('userStates.issue:42:80.watched', false)
        ->where('userStates.comic:42.watched', $drop));
})->with([true, false]);

test('a later jump cannot drop earlier issues even if an old prompt is accepted', function () {
    fakeReadingVolume();
    $this->actingAs(User::factory()->create());
    $read = ['watched_at' => 'now'];
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:80']), $read + ['ask_earlier' => true])->assertCreated();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:99']), $read + ['drop_earlier' => 2])->assertCreated();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.nextEpisode.issueNumber', '1')
        ->where('userStates.issue:42:90.status', null)
        ->where('userStates.comic:42.progress', 2));
});

test('starting at number 500 records 500 skips without fetching 500 individual details', function () {
    enableComicsModule();
    $entries = array_map(fn (int $number) => [
        'id' => 1000 + $number, 'issue_number' => (string) $number,
    ], range(0, 715));
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues($entries)),
        '*/issues/*' => function (Request $request) use ($entries) {
            $page = array_slice($entries, (int) $request['offset'], (int) $request['limit']);

            return Http::response(['status_code' => 1, 'results' => array_map(
                fn (array $entry) => $entry + ['volume' => ['id' => 42]], $page,
            )]);
        },
        '*/issue/4000-1500/*' => Http::response(['status_code' => 1, 'results' => ['volume' => ['id' => 42], 'id' => 1500]]),
    ]);
    $this->actingAs(User::factory()->create());
    $read = ['watched_at' => '2025-03-01'];
    $url = route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:1500']);
    $this->postJson($url, $read + ['ask_earlier' => true])->assertConflict()->assertJsonPath('meta.earlierIssues', 500);
    $assertBatch = observeSeriesPlays();
    $this->postJson($url, $read + ['drop_earlier' => 500])->assertCreated();
    $assertBatch(501, 6);
    Http::assertSentCount(7);
    expect(Play::query()->where('outcome', 'completed')->count())->toBe(1)
        ->and(Play::query()->where('outcome', 'dropped')->count())->toBe(500)
        ->and(MediaItem::query()->count())->toBe(717);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.nextEpisode.issueNumber', '501')->where('userStates.comic:42.progress', 1)
        ->where('userStates.issue:42:1000.status', 'dropped'));
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => 'dropped'])->assertOk();
    $this->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null])->assertOk();
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page
        ->where('userStates.comic:42.nextEpisode.issueNumber', '501')->where('userStates.comic:42.progress', 1)
        ->where('userStates.issue:42:1000.status', 'dropped'));
});

test('the first issue shortcut resolves the sale date of the selected issue even when the series has no date', function () {
    enableComicsModule();
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues([['id' => 80, 'issue_number' => '0'], ['id' => 90, 'issue_number' => '1']])),
        '*/issue/4000-80/*' => Http::response(['status_code' => 1, 'results' => [
            'volume' => ['id' => 42], 'id' => 80, 'cover_date' => '1993-10-31', 'store_date' => '1993-08-19',
        ]]),
    ]);
    $this->actingAs(User::factory()->create());
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'release', 'next_issue' => true])->assertCreated();
    $play = Play::query()->with('mediaItem')->sole();
    expect($play->mediaItem->provider_ref)->toBe('42:80')->and($play->watched_at->toDateString())->toBe('1993-08-19');
});

function fakeIssueBatch(int $count, ?int $missing = null): void
{
    enableComicsModule();
    $entries = array_map(fn (int $number) => ['id' => 1000 + $number, 'issue_number' => (string) $number], range(0, $count - 1));
    $row = fn (int $id) => ['id' => $id, 'volume' => ['id' => 42], 'cover_date' => '1994-10-31', 'store_date' => $id === 1000 ? null : '1994-08-19'];
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues($entries)),
        '*/issue/4000-1000/*' => Http::response(['status_code' => 1, 'results' => $row(1000)]),
        '*/issue/4000-1001/*' => Http::response(['status_code' => 1, 'results' => $row(1001)]),
        '*/issues/*' => function (Request $request) use ($entries, $row, $missing) {
            $ids = array_column(array_slice($entries, (int) $request['offset'], 100), 'id');

            return Http::response(['status_code' => 1, 'results' => array_map($row, array_reverse(array_diff($ids, [$missing])))]);
        },
    ]);
}

test('the first issue falls back to its cover date without claiming a sale date', function () {
    fakeIssueBatch(3);
    $this->actingAs(User::factory()->create());
    $this->get(route('issue.details', ['ref' => 42, 'issue' => 1000]))->assertInertia(fn (Assert $page) => $page->where('issue.releaseDate', '1994-10-31')->where('issue.extra.credits.saleDate', null));
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'release', 'next_issue' => true])->assertCreated();
    expect(Play::query()->sole()->watched_at->toDateString())->toBe('1994-10-31');
});

test('read all stores missing issues once with their own dates, keeping earlier drops and dated readings', function () {
    fakeIssueBatch(4);
    $user = User::factory()->create();
    $this->actingAs($user);
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:1001']), ['watched_at' => '2025-03-01', 'drop_earlier' => 1])->assertCreated();
    $request = ['watched_at' => 'release', 'all_issues' => true];
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), $request)->assertCreated()->assertJsonPath('meta.created', 2);
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), $request)->assertCreated()->assertJsonPath('meta.created', 0);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertInertia(fn (Assert $page) => $page->where('userStates.comic:42.watched', true)
        ->where('userStates.issue:42:1000.status', 'dropped')
        ->where('userStates.issue:42:1001.plays', 1)->where('userStates.comic:42.nextEpisode', null));
    $this->get(route('users.history', ['user' => $user]))->assertInertia(fn (Assert $page) => $page
        ->has('entries', 4)->where('entries.0.day', '2025-03-01')->where('entries.1.day', '2025-03-01')
        ->where('entries.2.day', '1994-08-19')->where('entries.3.day', '1994-08-19'));
});

test('a missing row on a later page prevents a partial read all', function () {
    fakeIssueBatch(104, 1102);
    $this->actingAs(User::factory()->create());
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'now', 'all_issues' => true])->assertStatus(503);
    expect(Play::query()->count())->toBe(0);
});

test('a full 716 issue run gets one index and eight pages instead of fetching every detail', function () {
    fakeIssueBatch(716);
    $this->actingAs(User::factory()->create());
    $assertBatch = observeSeriesPlays();
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'release', 'all_issues' => true])
        ->assertCreated()->assertJsonPath('meta.created', 716);
    $assertBatch(716, 8);
    Http::assertSentCount(9);
    expect(Play::query()->whereHas('mediaItem', fn ($query) => $query->where('type', 'issue'))->count())->toBe(716);
});

/** One event must still identify every written play across database batches. */
function observeSeriesPlays(): Closure
{
    $inserts = 0;
    $events = [];
    DB::listen(function (QueryExecuted $query) use (&$inserts) {
        if (str_starts_with($query->sql, 'insert into "plays"')) {
            $inserts++;
        }
    });
    Event::listen(PlayRecorded::class, function (PlayRecorded $event) use (&$events) {
        $events[] = $event;
    });

    return function (int $count, int $budget) use (&$inserts, &$events) {
        expect($inserts)->toBeGreaterThan(0)->toBeLessThanOrEqual($budget)
            ->and($events)->toHaveCount(1)
            ->and($events[0]->plays)->toHaveCount($count)
            ->and(array_column($events[0]->plays, 'playId'))->toEqualCanonicalizing(Play::query()->pluck('id')->all());
    };
}

test('the reading shelf reuses neighbouring artwork from the page that was already requested', function (bool $alreadyStored) {
    enableComicsModule();
    $entries = [['id' => 80, 'issue_number' => '0'], ['id' => 90, 'issue_number' => '1'], ['id' => 99, 'issue_number' => '2']];
    $first = ['id' => 80, 'volume' => ['id' => 42], 'store_date' => '2000-01-05'];
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues($entries)),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            $first,
            ['id' => 90, 'volume' => ['id' => 42], 'image' => ['medium_url' => 'https://example.test/next.jpg']],
            ['id' => 99, 'volume' => ['id' => 43], 'image' => ['medium_url' => 'https://example.test/foreign.jpg']],
        ]]),
        '*/issue/*' => Http::response(['status_code' => 1, 'results' => $first]),
    ]);
    if ($alreadyStored) {
        app(TitleStore::class)->persist('comic', '42', 'en');
    }

    $this->actingAs(User::factory()->create());
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk();
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:80']), ['watched_at' => 'now'])->assertCreated();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.nextPart.ref', '42:90')
        ->where('playing.0.nextPart.posterPath', 'https://example.test/next.jpg'));
    expect(MediaItem::query()->where('provider_ref', '42:99')->sole()->poster_path)->toBeNull();
    Http::assertSentCount(3);
})->with([true, false]);

test('opening the gallery after a direct reading makes the cached next cover available without a catalog write', function () {
    enableComicsModule();
    $entries = [['id' => 80, 'issue_number' => '0'], ['id' => 90, 'issue_number' => '1']];
    $first = ['id' => 80, 'volume' => ['id' => 42], 'store_date' => '2000-01-05'];
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues($entries)),
        '*/issue/*' => Http::response(['status_code' => 1, 'results' => $first]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            $first, ['id' => 90, 'volume' => ['id' => 42], 'image' => ['medium_url' => 'https://example.test/next.jpg']],
        ]]),
    ]);
    $this->actingAs(User::factory()->create());
    $this->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:80']), ['watched_at' => 'now'])->assertCreated();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('playing.0.nextPart.posterPath', null));
    Http::assertSentCount(2);
    $this->get(route('title.details', ['type' => 'comic', 'ref' => 42]))->assertOk();
    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('playing.0.nextPart.ref', '42:90')
        ->where('playing.0.nextPart.posterPath', 'https://example.test/next.jpg'));
    expect(MediaItem::query()->where('provider_ref', '42:90')->sole()->poster_path)->toBeNull();
    Http::assertSentCount(3);
});

test('individual and bulk reading use the same sale date even when only one response has it', function (bool $onDetail, string $sale) {
    enableComicsModule();
    $issue = ['id' => 101, 'volume' => ['id' => 42], 'cover_date' => '2000-02-01'];
    $store = ['store_date' => $sale];
    Http::fake([
        '*/volume/*' => Http::response(volumeWithIssues([['id' => 100, 'issue_number' => '0'], ['id' => 101, 'issue_number' => '1']])),
        '*/issue/4000-101/*' => Http::response(['status_code' => 1, 'results' => $issue + ($onDetail ? $store : [])]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 100, 'volume' => ['id' => 42], 'store_date' => '2000-01-01'],
            $issue + ($onDetail ? [] : $store),
        ]]),
    ]);

    $this->actingAs(User::factory()->create());
    $series = route('title.details', ['type' => 'comic', 'ref' => 42]);
    $details = route('issue.details', ['ref' => 42, 'issue' => 101]);
    $this->get($onDetail ? $details : $series)->assertOk();
    $this->get($onDetail ? $series : $details)->assertOk();
    $this->postJson(route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']), ['watched_at' => 'release', 'all_issues' => true])->assertCreated();
    $saved = MediaItem::query()->where('provider_ref', '42:101')->sole();
    expect($saved->release_date->toDateString())->toBe($sale)
        ->and($saved->plays()->first()?->watched_at->toDateString())->toBe($sale === '2099-01-01' ? null : $sale);
    $this->get($series)->assertInertia(fn (Assert $page) => $page
        ->where('issuePage.cards.1.releaseDate', $sale)
        ->where('issuePage.cards.1.extra.saleDate', $sale));
    $this->get($details)->assertInertia(fn (Assert $page) => $page
        ->where('issue.releaseDate', $sale)
        ->where('issue.extra.credits.saleDate', $sale));
    Http::assertSentCount(3);
})->with([true, false])->with(['2099-01-01', '2000-01-23']);

test('issue portraits spend only a spare call, match by id and carry over to another issue', function () {
    enableComicsModule();
    $entries = [['id' => 51, 'issue_number' => '1'], ['id' => 52, 'issue_number' => '2']];
    $credits = [['id' => 7, 'name' => 'Echo'], ['id' => 3, 'name' => 'Wave'], ['name' => 'Unknown'], ['id' => 8, 'name' => 'Silent']];
    $issue = fn (int $id) => Http::response(['status_code' => 1, 'results' => [
        'id' => $id, 'volume' => ['id' => 42], 'character_credits' => $credits,
    ]]);
    Http::fake([
        '*/volume/4050-42/*' => Http::response(volumeWithIssues($entries)),
        '*/issue/4000-51/*' => $issue(51),
        '*/issue/4000-52/*' => $issue(52),
        '*/characters/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 3, 'count_of_issue_appearances' => '0', 'image' => ['medium_url' => 'https://example.test/3.jpg']],
            ['id' => 9, 'image' => ['small_url' => 'https://example.test/9.jpg']],
            ['id' => 8, 'count_of_issue_appearances' => 109, 'image' => ['small_url' => 'javascript:alert(1)']],
            ['id' => 7, 'count_of_issue_appearances' => -5, 'image' => ['small_url' => 'https://example.test/7.jpg', 'super_url' => 'https://example.test/large.jpg']],
        ]]),
    ]);
    $first = route('issue.details', ['ref' => 42, 'issue' => 51]);
    $second = route('issue.details', ['ref' => 42, 'issue' => 52]);
    $this->actingAs(User::factory()->create())->get($first)->assertInertia(fn (Assert $page) => $page
        ->where('characterPortraits', [])->has('issue.extra.credits.characters', 4));
    Http::assertSentCount(2);

    app()->forgetScopedInstances();
    $this->get($second)->assertInertia(fn (Assert $page) => $page->has('characterPortraits', 3)
        ->where('characterPortraits.7.url', 'https://example.test/7.jpg')->where('characterPortraits.3.url', 'https://example.test/3.jpg')
        ->where('characterPortraits.3.appearances', 0)->where('characterPortraits.7.appearances', null)
        ->where('characterPortraits.8.url', null)->where('characterPortraits.8.appearances', 109));
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request) => ($request['filter'] ?? null) === 'id:3|7|8' && $request['field_list'] === 'id,name,image,count_of_issue_appearances');
    $this->actingAs(User::factory()->create())->get($first)->assertInertia(fn (Assert $page) => $page->has('characterPortraits', 3)
        ->where('characterPortraits.8.appearances', 109));
    Http::assertSentCount(4);
});

test('a failed portrait batch preserves a known character and never retries or paginates', function () {
    enableComicsModule();
    $characters = array_map(fn (int $id) => ['id' => $id, 'name' => 'Hero '.$id], range(1, 120));
    Http::fake([
        '*/character/4005-7/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 7, 'name' => 'Echo', 'count_of_issue_appearances' => 65, 'image' => ['small_url' => 'https://example.test/7.jpg'],
        ]]),
        '*/volume/4050-42/*' => Http::response(volumeWithIssues([['id' => 51, 'issue_number' => '1']])),
        '*/issue/4000-51/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 51, 'volume' => ['id' => 42], 'character_credits' => $characters,
        ]]),
        '*/characters/*' => Http::response([], 503),
    ]);

    $provider = app(ComicVineProvider::class);
    $provider->character('7', 1);
    $provider->issueIndex('42');
    app()->forgetScopedInstances();
    Http::assertSentCount(2);
    $this->actingAs(User::factory()->create())->get(route('issue.details', ['ref' => 42, 'issue' => 51]))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->has('issue.extra.credits.characters', 120)
        ->has('characterPortraits', 1)->where('characterPortraits.7.appearances', 65)->where('characterPortraits.7.url', 'https://example.test/7.jpg'));
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request) => ($request['filter'] ?? null) === 'id:'.implode('|', array_diff(range(1, ComicVineClient::PAGE_SIZE + 1), [7])));
});

test('URL-only portraits are enriched once, with the old URL still usable when a batch is unavailable', function () {
    enableComicsModule();
    $entry = ['id' => 51, 'issue_number' => '1'];
    $credits = [['id' => 7, 'name' => 'Echo'], ['id' => 3, 'name' => 'Wave']];
    Cache::put('comicvine:character-portrait:7', 'https://example.test/echo.jpg');
    Cache::put('comicvine:character-portrait:3', 'https://example.test/wave.jpg');
    Http::fake([
        '*/volume/4050-42/*' => Http::response(volumeWithIssues([$entry])),
        '*/issue/4000-51/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 51, 'volume' => ['id' => 42], 'character_credits' => $credits,
        ]]),
        '*/characters/*' => Http::sequence()->pushStatus(503)->push(['status_code' => 1, 'results' => [
            ['id' => 3, 'count_of_issue_appearances' => 450],
            ['id' => 7, 'count_of_issue_appearances' => 28, 'image' => ['small_url' => 'https://example.test/fresh.jpg']],
        ]]),
    ]);
    $url = route('issue.details', ['ref' => 42, 'issue' => 51]);
    $this->actingAs(User::factory()->create());
    foreach ([2, 3] as $requests) {
        app()->forgetScopedInstances();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('characterPortraits.7.url', 'https://example.test/echo.jpg')->where('characterPortraits.7.appearances', null));
        Http::assertSentCount($requests);
    }
    foreach (range(1, 2) as $visit) {
        app()->forgetScopedInstances();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('characterPortraits.7.url', 'https://example.test/fresh.jpg')->where('characterPortraits.7.appearances', 28)
            ->where('characterPortraits.3.url', 'https://example.test/wave.jpg')->where('characterPortraits.3.appearances', 450));
        Http::assertSentCount(4);
    }
});

test('manual issue refresh updates the issue and its displayed title without reloading siblings or rewriting history', function (bool $saved, int $ttl) {
    enableComicsModule();
    $volume = fn (string $title) => volumeWithIssues([
        ['id' => 51, 'issue_number' => '1', 'name' => $title], ['id' => 52, 'issue_number' => '2'],
    ]);
    $issue = fn (string $desc, string $date) => ['status_code' => 1, 'results' => [
        'id' => 51, 'volume' => ['id' => 42], 'store_date' => $date, 'description' => $desc,
        'image' => ['medium_url' => 'https://example.test/'.$desc.'.jpg'],
        'character_credits' => [['id' => 7, 'name' => 'Echo']],
    ]];
    Http::fake([
        '*/volume/4050-42/*' => Http::sequence()->push($volume('First'))->push($volume('Updated')),
        '*/issue/4000-51/*' => Http::sequence()->push($issue('old', '2000-01-01'))->push($issue('fresh', '2000-01-02')),
        '*/characters/*' => Http::response(['status_code' => 1, 'results' => [['id' => 7, 'count_of_issue_appearances' => 29]]]),
    ]);
    $url = route('issue.details', ['ref' => 42, 'issue' => 51]);
    $target = ['type' => 'issue', 'ref' => '42:51'];
    $this->actingAs(User::factory()->create())->get($url)->assertInertia(fn (Assert $page) => $page->where('issue.overview', 'old'));
    if ($saved) {
        $this->postJson(route('ui.media.plays.store', $target), ['watched_at' => 'release'])->assertCreated();
        $play = Play::query()->sole();
        $sibling = MediaItem::query()->where('provider_ref', '42:52')->sole();
    }
    Http::assertSentCount(2);
    config(['tracker.comicvine.cache.details' => $ttl]);
    app()->forgetScopedInstances();
    $this->from($url)->post(route('media.refresh'), $target)->assertInertia(fn (Assert $page) => $page
        ->url(route('issue.details', ['ref' => 42, 'issue' => 51], absolute: false))->where('characterPortraits', [])
        ->where('issue.title', 'Updated')->where('issue.overview', 'fresh')->where('issue.releaseDate', '2000-01-02'));
    Http::assertSentCount(4);
    if ($saved) {
        $stored = MediaItem::query()->where('provider_ref', '42:51')->sole();
        expect($stored->title)->toBe('Updated')->and($stored->poster_path)->toBe('https://example.test/fresh.jpg')
            ->and($stored->release_date->toDateString())->toBe('2000-01-02')
            ->and($sibling->fresh()->getAttributes())->toEqual($sibling->getAttributes())
            ->and(Play::query()->sole()->getAttributes())->toEqual($play->getAttributes());
    } else {
        expect(MediaItem::query()->count())->toBe(0);
    }
    if ($ttl > 0) {
        app()->forgetScopedInstances();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('characterPortraits.7.appearances', 29));
        Http::assertSentCount(5);
    }
})->with([true, false])->with([0, 3600]);

test('a failed manual issue refresh keeps the saved details and previous good response', function () {
    enableComicsModule();
    Http::fake([
        '*/volume/4050-42/*' => Http::response(volumeWithIssues([['id' => 51, 'issue_number' => '1', 'name' => 'First']])),
        '*/issue/4000-51/*' => Http::sequence()->push(['status_code' => 1, 'results' => [
            'id' => 51, 'volume' => ['id' => 42], 'description' => 'Known', 'store_date' => '2000-01-01',
        ]])->pushStatus(503),
    ]);

    $issue = app(TitleStore::class)->persist('issue', '42:51', 'en');
    $url = route('issue.details', ['ref' => 42, 'issue' => 51]);
    $this->actingAs(User::factory()->create())->from($url)
        ->post(route('media.refresh'), ['type' => 'issue', 'ref' => '42:51'])->assertStatus(503);
    expect($issue->fresh()->getAttributes())->toEqual($issue->getAttributes());
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('issue.overview', 'Known'));
    Http::assertSentCount(4);
});
