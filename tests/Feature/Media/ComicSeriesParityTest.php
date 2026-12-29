<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Media\ResolveNowPlaying;
use App\Actions\Media\ResolveUpNext;
use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Catalog\MediaItemSummaries;
use App\Catalog\TitleStore;
use App\Library\LibraryStates;
use App\Library\WatchedAt;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Two equivalent reading orders. Index zero addresses the root, one to four
 * address its parts. Neither issue ids nor provider order follow that order.
 */
final readonly class SeriesPair
{
    private const PRINTED = ['0', '1', '500', '500A'];

    /** @param array<string, list<MediaItem>> $trees */
    public function __construct(public User $user, public array $trees) {}

    public static function create(?string $firstRelease = '2020-01-01', ?Closure $onFetch = null): self
    {
        enableComicsModule();
        $dates = [$firstRelease, '2020-02-01', '2020-03-01', '2020-04-01'];
        $ids = [79, 23, 58, 12];
        $entries = $rows = [];
        foreach (self::PRINTED as $i => $label) {
            $id = $ids[$i];
            $entries[] = ['id' => $id, 'name' => "Part $label", 'issue_number' => $label];
            $rows[$id] = ['id' => $id, 'volume' => ['id' => 42], 'store_date' => $i === 0 ? null : $dates[$i], 'cover_date' => $i === 0 ? $dates[$i] : '2020-05-01'];
        }

        $answer = fn (array $results) => Http::response(['status_code' => 1, 'results' => $results]);
        Http::fake([
            '*/volume/*' => $answer(['id' => 42, 'name' => 'The Signal', 'issues' => array_reverse($entries), 'count_of_issues' => count($entries)]),
            '*/issues/*' => fn () => $onFetch?->__invoke() ?? $answer(array_values($rows)),
            '*/issue/*' => function (Request $request) use ($answer, $rows, $onFetch) {
                preg_match('/4000-(\d+)/', $request->url(), $matches);

                return $onFetch?->__invoke() ?? $answer($rows[$matches[1]]);
            },
        ]);

        $show = showWithRefs('431', [1 => $dates]);
        $comic = app(TitleStore::class)->persist('comic', '42', 'en');
        $issues = $comic->children()->orderBy('number')->get();
        expect($issues->pluck('provider_ref')->all())->toBe(['42:79', '42:23', '42:58', '42:12']);

        return new self(User::factory()->create(), [
            'show' => [$show, ...seasonOf($show, 1)->children()->orderBy('number')->get()],
            'comic' => [$comic, ...$issues],
        ]);
    }

    public static function inCycle(int $cycle): self
    {
        $pair = self::create();
        for ($number = 1; $number < $cycle; $number++) {
            $pair->mark(0);
            $pair->write('POST', 'attempts.store', status: 201);
        }

        return $pair;
    }

    /** @return array<string, mixed> */
    public function write(string $method, string $endpoint, int $slot = 0, array $data = [], int $status = 200): array
    {
        // Leave the provider pacing window between clicks so both writes see the same clock.
        test()->travel(1)->minute();
        $answers = [];
        foreach ($this->trees as $type => $tree) {
            $item = $tree[$slot];
            $body = $data;
            if ($endpoint === 'plays.store' && $slot === 0) {
                if (Arr::pull($body, 'next')) {
                    $body[$type === 'show' ? 'next_episode' : 'next_issue'] = true;
                } elseif ($type === 'comic') {
                    $body['all_issues'] = true;
                }
            }

            $url = route("ui.media.$endpoint", ['type' => $item->type, 'ref' => $item->provider_ref]);
            $response = test()->actingAs($this->user)->json($method, $url, $body)->assertStatus($status);
            if ($response->isSuccessful()) {
                $response->assertJsonStructure(['states' => ["{$item->type}:{$item->provider_ref}"]]);
            }
            $answers[$type] = $this->snapshot($tree, $response);
        }

        expect($answers['comic'])->toBe($answers['show'], "$method $endpoint at $slot");

        return $answers['comic'];
    }

    public function mark(int $slot, string $when = 'now', bool $next = false): array
    {
        $body = ['watched_at' => $when, ...($next ? ['next' => true] : [])];

        return $this->write('POST', 'plays.store', $slot, $body, 201);
    }

    public function status(?string $status, int $slot = 0, int $code = 200): array
    {
        return $this->write('PUT', 'status.update', $slot, ['status' => $status], $code);
    }

    public function read(string $endpoint, int $slot = 0, array $query = []): array
    {
        $answers = [];
        foreach ($this->trees as $type => $tree) {
            $item = $tree[$slot];
            $url = route("ui.media.$endpoint", ['type' => $item->type, 'ref' => $item->provider_ref, ...$query]);
            $cycleIds = $this->cycleIds($tree[0]);
            $rows = test()->actingAs($this->user)->getJson($url)->assertOk()->json('data');
            $answers[$type] = [];
            foreach ($rows as $row) {
                if (isset($row['media'])) {
                    $row['position'] = array_search($row['media']['ref'], array_column($tree, 'provider_ref'), true);
                    expect($row['position'])->toBeInt()
                        ->and($row['media']['type'])->toBe($tree[$row['position']]->type);
                    unset($row['media']);
                }
                if ($endpoint === 'cycles.index') {
                    expect($row['cycleId'] ?? null)->toBe($cycleIds[$row['number']] ?? null);
                    unset($row['cycleId']);
                }
                $answers[$type][] = Arr::except($row, 'id');
            }
        }

        expect($answers['comic'])->toBe($answers['show']);

        return $answers['comic'];
    }

    /** @return array<int, int> */
    private function cycleIds(MediaItem $root): array
    {
        return WatchCycle::query()->where('user_id', $this->user->id)->where('media_item_id', $root->id)->pluck('id', 'number')->all();
    }

    /** @param list<MediaItem> $tree */
    private function snapshot(array $tree, TestResponse $response): array
    {
        $summaries = array_map(MediaItemSummaries::summary(...), $tree);
        $states = app(LibraryStates::class)->resolve($this->user, $summaries);
        $fresh = json_decode(json_encode($states, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if ($response->isSuccessful()) {
            $key = $response->json('data.type').':'.$response->json('data.ref');
            $response->assertJsonPath('data.state', $fresh[$key]);
        }
        $entries = LibraryEntry::query()->where('user_id', $this->user->id)->where('root_id', $tree[0]->id)->get()->keyBy('media_item_id');
        $cycleIds = $this->cycleIds($tree[0]);
        $projection = $cards = [];
        foreach ($tree as $slot => $item) {
            $key = $summaries[$slot]->key();
            $state = $fresh[$key];
            if ($response->isSuccessful() && ($slot === 0 || isset($response->json('states')[$key]))) {
                $response->assertJsonPath("states.$key", $state);
            }
            if ($item->type === 'comic') {
                // Older clients read the count through these two aliases.
                $progress = $state['watchedEpisodes'] ?: null;
                expect($state['progress'])->toBe($progress)
                    ->and($state['droppedAmount'])->toBe($state['status'] === 'dropped' ? $progress : null);
                $state['progress'] = $state['droppedAmount'] = null;
            }
            if ($state['nextEpisode'] !== null) {
                $next = $tree[$state['nextEpisode']['number']];
                expect($state['nextEpisode']['ref'])->toBe($next->provider_ref)
                    ->and($state['nextEpisode']['type'])->toBe($next->type)
                    ->and($state['nextEpisode']['seasonNumber'])->toBe($next->type === 'episode' ? 1 : null);
                if ($next->type === 'issue') {
                    $printed = self::PRINTED[$next->number - 1];
                    expect($state['nextEpisode']['issueNumber'])->toBe($printed)
                        ->and($state['nextEpisode']['title'])->toBe("Part $printed");
                }
                $state['nextEpisode'] = $next->number;
            }
            expect($state['cycleId'] ?? null)->toBe($cycleIds[$state['cycle']] ?? null);
            $cards[] = Arr::except($state, ['remainingMinutes', 'watchedMinutes', 'cycleId']);
            $entry = $entries->get($item->id);
            if ($entry !== null) {
                expect($entry->next_episode_id)->toBe($state['nextEpisode'] === null ? null : $tree[$state['nextEpisode']]->id);
                $projection[$slot] = Arr::except($entry->getAttributes(), [
                    'id', 'media_item_id', 'root_id', 'next_episode_id', 'progress', 'dropped_amount', 'remaining_minutes', 'watched_minutes',
                ]);
            }
        }

        return ['cards' => $cards, 'projection' => $projection, 'meta' => $response->json('meta')];
    }
}

test('first and next traverse zero, a gap and a suffixed issue in the same order as regular episodes', function () {
    $pair = SeriesPair::create();
    expect($pair->mark(0, 'release', next: true)['cards'][1]['watchedAt'])->toStartWith('2020-01-01');
    expect($pair->mark(3)['cards'][0])->toMatchArray(['watchedEpisodes' => 2, 'nextEpisode' => 2]);
    expect($pair->mark(0, next: true)['cards'][0]['nextEpisode'])->toBe(4);
    expect($pair->mark(0, next: true)['cards'][0])->toMatchArray(['watchedEpisodes' => 4, 'watched' => true, 'nextEpisode' => null]);
    $pair->write('POST', 'plays.store', data: ['watched_at' => 'now', 'next' => true], status: 422);
});

test('skip, restore and replace a skip inside the same cycle', function (int $cycle) {
    $pair = SeriesPair::inCycle($cycle);
    $pair->mark(1);
    $pair->status('dropped', 2);
    $pair->mark(4);
    $closed = $pair->status('dropped', 3)['cards'];
    expect($closed[0])->toMatchArray(['watched' => true, 'watchedEpisodes' => 2, 'skippedEpisodes' => 2, 'remainingEpisodes' => 0, 'completedCycles' => $cycle, 'nextEpisode' => null])
        ->and($closed[3])->toMatchArray(['status' => 'dropped', 'watched' => false]);

    expect($pair->status(null, 2)['cards'][0])->toMatchArray(['watched' => false, 'nextEpisode' => 2, 'skippedEpisodes' => 1]);
    $replaced = $pair->mark(3)['cards'];
    expect($replaced[0])->toMatchArray(['watchedEpisodes' => 3, 'skippedEpisodes' => 0, 'remainingEpisodes' => 1])
        ->and($replaced[3])->toMatchArray(['watched' => true, 'status' => null]);
    $pair->status('dropped', 3, 422);
    expect($pair->mark(0, next: true)['cards'][0]['completedCycles'])->toBe($cycle);
})->with([1, 2]);

test('skipping the whole run never invents a completion', function () {
    $pair = SeriesPair::create();
    foreach (range(1, 4) as $slot) {
        $pair->status('dropped', $slot);
    }

    $empty = $pair->mark(0);
    expect($empty['cards'][0])->toMatchArray(['watched' => false, 'watchedEpisodes' => 0, 'skippedEpisodes' => 4, 'completedCycles' => 0, 'plays' => 0, 'nextEpisode' => null])
        ->and($empty['meta']['created'])->toBe(0);
    expect($pair->mark(4)['cards'][0])->toMatchArray(['watched' => true, 'watchedEpisodes' => 1, 'skippedEpisodes' => 3, 'completedCycles' => 1]);
});

test('pausing or dropping a series leaves its gap intact across resume', function (string $status, bool $resumeByPlay, int $cycle) {
    $pair = SeriesPair::inCycle($cycle);
    $pair->mark(3);
    $pair->status('dropped', 1);
    $paused = $pair->status($status)['cards'];
    expect($paused[0])->toMatchArray(['status' => $status, 'watchedEpisodes' => 1, 'skippedEpisodes' => 1, 'nextEpisode' => 2, 'remainingEpisodes' => 2]);

    if (! $resumeByPlay) {
        expect($pair->status(null)['cards'][0])->toMatchArray(['status' => null, 'nextEpisode' => 2]);
    }
    $resumed = $pair->mark(0, next: true)['cards'];
    expect($resumed[0])->toMatchArray(['status' => null, 'cycle' => $cycle, 'inProgress' => true, 'watchedEpisodes' => 2, 'skippedEpisodes' => 1, 'nextEpisode' => 4])
        ->and($resumed[1]['status'])->toBe('dropped')
        ->and($resumed[2]['watched'])->toBeTrue();
})->with(['on_hold', 'dropped'])->with(['read next' => true, 'clear status' => false])->with([1, 2]);

test('replays, a skip and a bulk completion fill only gaps and preserve each release date', function (int $cycle) {
    $pair = SeriesPair::inCycle($cycle);
    $pair->status('dropped', 2);
    $pair->mark(3, '2025-03-01T10:15');
    $pair->mark(3, '2025-03-02T10:15');
    $full = $pair->mark(0, 'release');
    expect($full['meta']['created'])->toBe(2)
        ->and($full['cards'][0])->toMatchArray(['watched' => true, 'watchedEpisodes' => 3, 'skippedEpisodes' => 1, 'plays' => 4 * $cycle])
        ->and($full['cards'][2]['status'])->toBe('dropped')
        ->and($full['cards'][0]['watchedAt'])->toStartWith('2025-03-02T10:15');
    // A card shows the latest date across cycles. Release dates in this
    // cycle may precede the previous cycle's entries.
    foreach ([1 => '2020-01-01', 3 => '2025-03-02T10:15', 4 => '2020-04-01'] as $slot => $when) {
        $plays = $pair->read('plays.index', $slot);
        expect(collect($plays)->firstWhere('cycle', $cycle)['watchedAt'])->toStartWith($when);
    }

    $repeat = $pair->mark(0);
    expect($repeat['meta']['created'])->toBe(0)
        ->and($repeat['cards'])->toBe($full['cards']);
    expect($pair->mark(3)['cards'][0])->toMatchArray(['plays' => 4 * $cycle + 1, 'completedCycles' => $cycle, 'watchedEpisodes' => 3]);

    $removed = $pair->write('DELETE', 'plays.destroy', 3);
    expect($removed['meta']['deleted'])->toBe(3)
        ->and($removed['cards'][0])->toMatchArray(['nextEpisode' => 3, 'watchedEpisodes' => 2, 'completedCycles' => $cycle - 1])
        ->and($removed['cards'][3])->toMatchArray(['watched' => false, 'plays' => $cycle - 1]);
})->with([1, 2]);

test('discarding progress clears the active cycle while preserving lists, ratings and favourites', function (string $status, int $cycle) {
    $pair = SeriesPair::inCycle($cycle);
    $watchlist = $pair->user->watchlist();
    $pair->mark(4);
    $pair->mark(4);
    $pair->status('dropped', 1);
    $pair->status($status);
    $pair->write('PUT', 'rating.update', 4, ['rating' => 7]);
    $pair->write('PUT', 'favorite.update', data: ['favorite' => true]);
    $pair->write('PUT', 'lists.update', 4, ['list_ids' => [$watchlist->id]]);

    $cards = $pair->write('DELETE', 'plays.destroy')['cards'];
    expect($cards[0])->toMatchArray(['inProgress' => $cycle === 2, 'watchedEpisodes' => 0, 'skippedEpisodes' => 0, 'nextEpisode' => 1, 'status' => null, 'favorite' => true, 'cycle' => $cycle])
        ->and($cards[4])->toMatchArray(['rating' => 7, 'listIds' => [$watchlist->id]])
        ->and(array_column($cards, 'watched'))->toBe([false, false, false, false, false])
        ->and(Play::query()->count())->toBe(8 * ($cycle - 1));

    foreach ([4, 2, 1, 3] as $i => $slot) {
        expect($pair->mark($slot)['cards'][0]['watchedEpisodes'])->toBe($i + 1);
    }
    $empty = $pair->write('DELETE', 'plays.destroy');
    expect($empty['meta']['deleted'])->toBe(4)
        ->and($empty['cards'])->toBe($cards);
})->with(['on_hold', 'dropped'])->with([1, 2]);

test('only a root that has stopped after a play or finished can start over from the status window', function () {
    $pair = SeriesPair::create();
    $pair->write('POST', 'attempts.store', status: 422);
    $pair->write('POST', 'cycles.store', status: 422);
    $pair->write('POST', 'attempts.store', 1, status: 422);
    $pair->write('POST', 'cycles.store', 1, status: 422);
    $pair->status('on_hold', 1, 422);
    expect($pair->status('dropped')['cards'][0])->toMatchArray(['canStartOver' => false, 'remainingEpisodes' => 4, 'skippedEpisodes' => 0]);
    $pair->write('POST', 'attempts.store', status: 422);
    $pair->mark(4);
    expect($pair->status('on_hold')['cards'][0]['canStartOver'])->toBeFalse();
    $pair->write('POST', 'attempts.store', status: 422);
    expect($pair->status('dropped')['cards'][0]['canStartOver'])->toBeTrue();
    $paused = $pair->status('on_hold');
    expect($paused['cards'][0])->toMatchArray(['status' => 'on_hold', 'droppedAt' => null])
        ->and(Play::query()->count())->toBe(2);
    $dropped = $pair->status('dropped');
    $new = $pair->write('POST', 'attempts.store', status: 201);
    expect($new['cards'][0])->toMatchArray(['cycle' => 2, 'inProgress' => true, 'watchedEpisodes' => 0, 'nextEpisode' => 1, 'status' => null]);
    expect($pair->write('POST', 'attempts.store', status: 201))->toBe($new);
    expect($pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 2])['cards'])->toBe($dropped['cards']);
});

test('a late drop and a no-op bulk write leave a completed cycle intact', function () {
    $pair = SeriesPair::create();
    $pair->mark(0);
    $dropped = $pair->status('dropped');
    expect($dropped['cards'][0])->toMatchArray(['watchedEpisodes' => 4, 'status' => 'dropped', 'completedCycles' => 1]);
    expect($pair->mark(0)['cards'])->toBe($dropped['cards']);
});

test('only active titles appear on the corresponding continuation shelf', function (string $status) {
    $pair = SeriesPair::create();
    $watch = fn () => app(ResolveUpNext::class)->execute($pair->user);
    $read = fn () => app(ResolveNowPlaying::class)->execute($pair->user);

    $pair->mark(3);
    expect($watch())->toHaveCount(1)
        ->and($watch()[0]->show->type)->toBe('show')
        ->and($read())->toHaveCount(1)
        ->and($read()[0]->media->type)->toBe('comic');

    $pair->status($status);
    expect($watch())->toBeEmpty()
        ->and($read())->toBeEmpty();

    $pair->status(null);
    expect($watch())->toHaveCount(1)
        ->and($read())->toHaveCount(1);
    $pair->mark(0);
    expect($watch())->toBeEmpty()
        ->and($read())->toBeEmpty();
})->with(['on_hold', 'dropped']);

test('cycle summaries count replays and skips and a stale cancellation cannot erase the wrong cycle', function () {
    $pair = SeriesPair::create();
    $pair->status('dropped', 1);
    $first = $pair->mark(0);
    $pair->write('POST', 'cycles.store', status: 201);
    $pair->write('POST', 'cycles.store', status: 422);
    $pair->mark(1, '2025-03-04');
    $pair->mark(1, '2025-01-03');
    $second = $pair->status('dropped', 2);
    $pair->write('POST', 'cycles.store', status: 201);
    $cycles = $pair->read('cycles.index');
    expect($cycles)->toHaveCount(3)
        ->and($cycles[0])->toMatchArray(['number' => 3, 'plays' => 0, 'isActive' => true, 'canCancel' => true, 'completed' => false])
        ->and($cycles[1])->toMatchArray(['number' => 2, 'plays' => 3, 'watchedEpisodes' => 1, 'canCancel' => false, 'completed' => false])
        ->and($cycles[2])->toMatchArray(['number' => 1, 'plays' => 4, 'watchedEpisodes' => 3, 'canCancel' => false, 'completed' => true]);
    $pair->mark(4, '2024-01-01');
    $pair->status('on_hold');
    $pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 2], status: 422);
    $cancel = $pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 3]);
    expect($cancel['cards'])->toBe($second['cards'])
        ->and($cancel['meta']['deleted'])->toBe(1);

    $pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 3], status: 422);
    $cancel = $pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 2]);
    expect($cancel['cards'])->toBe($first['cards'])
        ->and($cancel['meta']['deleted'])->toBe(3);
});

test('one removal preserves a replay, a completed cycle and a second account on the same series', function (string $which) {
    $owner = SeriesPair::create();
    $other = new SeriesPair(User::factory()->create(), $owner->trees);
    $owner->mark(4, '2025-03-01');
    $owner->mark(4, '2025-03-02');
    $owner->mark(0, 'release');
    $other->status('dropped', 4);
    $other->mark(2);
    $independent = $other->read('history.index');

    foreach ($owner->trees as $tree) {
        $play = Play::query()->historyOf($owner->user, $tree[4])->get()->$which();
        $url = route('ui.plays.destroy', ['play' => $play->id]);
        $this->actingAs($other->user)->deleteJson($url)->assertNotFound();
        $this->actingAs($owner->user)->deleteJson($url)->assertOk()
            ->assertJsonPath('data.state.plays', 1)
            ->assertJsonPath('data.state.watched', true)
            ->assertJsonPath("states.{$tree[0]->type}:{$tree[0]->provider_ref}.completedCycles", 1);
        $this->deleteJson($url)->assertNotFound();
    }

    $left = $owner->read('plays.index', 4);
    expect($left)->toHaveCount(1)
        ->and($left[0]['watchedAt'])->toStartWith($which === 'first' ? '2025-03-01' : '2025-03-02');
    $owner->write('DELETE', 'plays.destroy');
    projectEveryLibrary();
    expect($owner->read('history.index'))->toBeEmpty()
        ->and($other->read('history.index'))->toBe($independent);
    expect($other->mark(0, next: true)['cards'][0])->toMatchArray(['nextEpisode' => 3, 'watchedEpisodes' => 2, 'skippedEpisodes' => 1]);
})->with(['first', 'last']);

test('root history pages include the children and a drop in chronological order without a synthetic root completion', function () {
    $pair = SeriesPair::create();
    $pair->mark(4, '2020-06-01');
    $pair->mark(2, '2020-06-04');
    $pair->mark(2, '2020-06-02');
    $pair->status('dropped', 1);
    $pair->status('dropped');

    $history = $pair->read('history.index');
    expect(array_column($history, 'position'))->toBe([0, 1, 2, 2, 4])
        ->and(array_column($history, 'outcome'))->toBe(['dropped', 'dropped', 'completed', 'completed', 'completed'])
        ->and($pair->read('history.index', query: ['per_page' => 2, 'page' => 2]))->toBe(array_slice($history, 2, 2))
        ->and($pair->read('plays.index'))->toHaveCount(1)
        ->and($pair->read('plays.index', 2))->toHaveCount(2);
});

test('opening the comic and the issue agrees with an episode after a restart, a skip, cancellation and reset', function () {
    $pair = SeriesPair::create();
    $pages = [
        route('title.details', ['type' => 'comic', 'ref' => '42']),
        route('issue.details', ['ref' => '42', 'issue' => '12']),
    ];
    $check = function (array $cards) use ($pages) {
        foreach ($pages as $url) {
            $this->get($url)->assertInertia(fn (Assert $page) => $page
                ->where('userStates.comic:42.watchedEpisodes', $cards[0]['watchedEpisodes'])
                ->where('userStates.comic:42.inProgress', $cards[0]['inProgress'])
                ->where('userStates.comic:42.cycle', $cards[0]['cycle'])
                ->where('userStates.issue:42:12.watched', $cards[4]['watched'])
                ->where('userStates.issue:42:12.status', $cards[4]['status'])
                ->where('userStates.issue:42:12.plays', $cards[4]['plays']));
        }
    };

    $check($pair->mark(0)['cards']);
    $check($pair->write('POST', 'attempts.store', status: 201)['cards']);
    $check($pair->status('dropped', 4)['cards']);
    $check($pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 2])['cards']);
    $check($pair->write('DELETE', 'plays.destroy')['cards']);
});

test('a later release reopens a completed series for both a first run and a reread', function () {
    $one = SeriesPair::create();
    $two = new SeriesPair(User::factory()->create(), $one->trees);
    $one->mark(0);
    $two->mark(0);
    $two->write('POST', 'cycles.store', status: 201);
    $two->mark(1);

    $comic = $one->trees['comic'][0];
    $show = $one->trees['show'][0];
    $catalog = app(IssueCatalog::class);
    $catalog->sync($comic, [...$catalog->index($comic), new IssueEntry('80', '501', 'Part 501', 4)]);
    MediaItem::factory()->episode(seasonOf($show, 1), 5, '2026-07-01')->create();
    refreshTitle($show);
    refreshTitle($comic);

    foreach ([$show, $comic] as $root) {
        $finished = app(LibraryStates::class)->resolveItem($one->user, $root);
        $replay = app(LibraryStates::class)->resolveItem($two->user, $root);
        expect($finished->watched)->toBeFalse()
            ->and($finished->watchedEpisodes)->toBe(4)
            ->and($finished->airedEpisodes)->toBe(5)
            ->and($finished->nextEpisode->number)->toBe(5)
            ->and($replay->cycle)->toBe(2)
            ->and($replay->completedCycles)->toBe(0)
            ->and($replay->watchedEpisodes)->toBe(1)
            ->and($replay->remainingEpisodes)->toBe(4)
            ->and($replay->nextEpisode->number)->toBe(2);
    }
});

test('the first shortcut skips a part whose release date is still ahead', function () {
    $pair = SeriesPair::create('2030-01-01');
    $cards = $pair->mark(0, 'release', next: true)['cards'];
    expect($cards[1]['watched'])->toBeFalse()
        ->and($cards[2]['watchedAt'])->toStartWith('2020-02-01')
        ->and($cards[0])->toMatchArray(['watchedEpisodes' => 1, 'airedEpisodes' => 3, 'nextEpisode' => 3]);
});

test('a missing release and an explicit future timestamp leave no fabricated reading date', function () {
    $pair = SeriesPair::create(null);
    foreach ($pair->trees as $tree) {
        $url = route('ui.media.plays.store', ['type' => $tree[1]->type, 'ref' => $tree[1]->provider_ref]);
        foreach (['release', '2030-06-01T10:00'] as $when) {
            $this->actingAs($pair->user)->postJson($url, ['watched_at' => $when])->assertUnprocessable();
        }
    }
    expect(Play::query()->count())->toBe(0);
});

test('learning a release date on one account updates all affected projections', function (bool $bulk) {
    $one = SeriesPair::create('2030-01-01');
    $two = new SeriesPair(User::factory()->create(), $one->trees);
    $this->actingAs($one->user)->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:58']), ['watched_at' => 'now'])->assertCreated();
    if ($bulk) {
        $two->mark(0, 'release');
    } else {
        $this->actingAs($two->user)->putJson(route('ui.media.rating.update', ['type' => 'issue', 'ref' => '42:79']), ['rating' => 7])->assertOk();
    }
    $state = app(LibraryStates::class)->resolveItem($one->user, $one->trees['comic'][0]);
    expect($state->airedEpisodes)->toBe(3)
        ->and($state->nextEpisode->ref)->toBe('42:23')
        ->and($state->watchedEpisodes)->toBe(1);
})->with(['reading the series' => true, 'rating one issue' => false]);

test('selecting release on an individual future part cannot create future history', function (string $type) {
    $pair = SeriesPair::create('2030-01-01');
    $first = $pair->trees[$type][1];
    $url = route('ui.media.plays.store', ['type' => $first->type, 'ref' => $first->provider_ref]);
    $this->actingAs($pair->user)->postJson($url, ['watched_at' => 'release'])->assertUnprocessable();
    expect(Play::query()->count())->toBe(0);
})->with(['show', 'comic']);

test('skip on release uses the cover fallback or sale day and keeps an accepted retry idempotent', function (int $slot, string $release) {
    $pair = SeriesPair::create();
    $body = ['status' => 'dropped', 'dropped_at' => 'release'];
    $dropped = $pair->write('PUT', 'status.update', $slot, $body);
    expect($dropped['cards'][$slot]['droppedAt'])->toStartWith($release);
    expect($pair->write('PUT', 'status.update', $slot, $body))->toBe($dropped);
    foreach ($pair->trees as $tree) {
        $item = $tree[$slot];
        $url = route('ui.media.status.update', ['type' => $item->type, 'ref' => $item->provider_ref]);
        $id = Play::query()->historyOf($pair->user, $item)->sole()->id;
        $retry = ['status' => 'dropped', 'dropped_at' => '2025-01-03', 'play_id' => $id];
        $this->actingAs($pair->user)->putJson($url, $retry)->assertOk()
            ->assertJsonPath('data.state.droppedAt', $dropped['cards'][$slot]['droppedAt']);
        $this->postJson(route('ui.media.plays.store', ['type' => $item->type, 'ref' => $item->provider_ref]), ['watched_at' => 'now'])
            ->assertCreated()->assertJsonPath('data.state.status', null);
        $this->putJson($url, $retry)->assertUnprocessable()->assertJsonValidationErrors('play_id');
        expect(Play::query()->historyOf($pair->user, $item)->sole()->id)->toBe($id);
    }

    expect($pair->read('plays.index', $slot)[0]['outcome'])->toBe('completed');
})->with([[1, '2020-01-01'], [4, '2020-04-01']]);

test('replacing a skip and unmarking repeatedly are confined to cycle two', function () {
    $pair = SeriesPair::create();
    $pair->status('dropped', 2);
    $first = $pair->mark(0);
    $pair->write('POST', 'attempts.store', status: 201);
    $pair->status('dropped', 2);
    $pair->mark(2, '2025-02-01');
    $pair->mark(2, '2025-02-02');
    $pair->mark(4, '2025-02-03');
    $plays = $pair->read('plays.index', 2);
    expect(array_column($plays, 'cycle'))->toBe([1, 2, 2])
        ->and(array_column($plays, 'outcome'))->toBe(['dropped', 'completed', 'completed']);

    foreach ($pair->trees as $tree) {
        $item = $tree[2];
        $url = route('ui.media.status.update', ['type' => $item->type, 'ref' => $item->provider_ref]);
        $old = Play::query()->historyOf($pair->user, $item)->inCycle(null)->sole();
        $this->putJson($url, ['status' => 'dropped', 'play_id' => $old->id])->assertUnprocessable();
    }

    foreach ([2, 0] as $expected) {
        $result = $pair->write('DELETE', 'plays.destroy', 2);
        expect($result['meta']['deleted'])->toBe($expected)
            ->and($result['cards'][0])->toMatchArray(['cycle' => 2, 'watchedEpisodes' => 1, 'skippedEpisodes' => 0])
            ->and($result['cards'][2])->toMatchArray(['watched' => false, 'status' => null])
            ->and($result['cards'][4]['watched'])->toBeTrue();
    }

    foreach ([1, 0] as $expected) {
        $result = $pair->write('DELETE', 'plays.destroy');
        expect($result['meta']['deleted'])->toBe($expected)
            ->and($result['cards'][0])->toMatchArray(['cycle' => 2, 'watchedEpisodes' => 0, 'nextEpisode' => 1, 'inProgress' => true]);
    }
    expect($pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 2])['cards'])->toBe($first['cards']);
});

test('a skip requested on a future release cannot create a future drop', function (string $type) {
    $pair = SeriesPair::create('2030-01-01');
    $first = $pair->trees[$type][1];
    $url = route('ui.media.status.update', ['type' => $first->type, 'ref' => $first->provider_ref]);
    $this->actingAs($pair->user)->putJson($url, ['status' => 'dropped', 'dropped_at' => 'release'])->assertOk();
    expect(Play::query()->sole()->watched_at->isFuture())->toBeFalse();
})->with(['show', 'comic']);

test('explicit reading and skip times follow the viewer calendar on both sides of midnight', function () {
    $pair = SeriesPair::create();
    $pair->user->forceFill(['preferences' => ['timezone' => 'Europe/Warsaw']])->save();
    $pair->mark(4, '2026-07-01T00:15');
    $pair->write('PUT', 'status.update', 3, ['status' => 'dropped', 'dropped_at' => '2026-07-01T02:25']);

    $rows = $pair->read('history.index');
    expect(array_column($rows, 'watchedAt'))->toBe(['2026-07-01T00:25:00+00:00', '2026-06-30T22:15:00+00:00']);
});

test('guests and requests naming a play on another position cannot change status', function () {
    $pair = SeriesPair::create();
    foreach ($pair->trees as $tree) {
        $url = route('ui.media.status.update', ['type' => $tree[1]->type, 'ref' => $tree[1]->provider_ref]);
        $this->putJson($url, ['status' => 'dropped'])->assertUnauthorized();
    }

    $pair->mark(1);
    $id = Play::query()->where('media_item_id', $pair->trees['show'][1]->id)->sole()->id;
    $pair->write('PUT', 'status.update', 4, ['status' => 'dropped', 'play_id' => $id], 422);
    $pair->write('PUT', 'status.update', 0, ['status' => 'on_hold', 'play_id' => $id], 422);
    $pair->write('PUT', 'status.update', 0, ['status' => 'dropped', 'play_id' => $id], 422);
    expect($pair->read('history.index'))->toHaveCount(1)
        ->and($pair->read('plays.index', 1)[0]['outcome'])->toBe('completed');
});

test('a provider outage during a reread preserves prior cycles, skips, ratings and the reading gap', function () {
    $offline = false;
    $pair = SeriesPair::create(onFetch: function () use (&$offline) {
        return $offline ? Http::response([], 503) : null;
    });
    $pair->mark(3);
    $first = $pair->status('dropped');
    $pair->write('POST', 'attempts.store', status: 201);
    $pair->status('dropped', 2);
    $pair->write('PUT', 'rating.update', 3, ['rating' => 7]);
    $before = $pair->read('history.index');
    $cycles = $pair->read('cycles.index');
    $offline = true;
    $url = route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']);
    foreach (['next_issue', 'all_issues'] as $action) {
        $this->postJson($url, ['watched_at' => 'release', $action => true])->assertStatus(503);
        expect($pair->read('history.index'))->toBe($before)
            ->and($pair->read('cycles.index'))->toBe($cycles);
    }

    $local = $pair->mark(3)['cards'];
    expect($local[0])->toMatchArray(['watchedEpisodes' => 1, 'skippedEpisodes' => 1, 'nextEpisode' => 1])
        ->and($local[3])->toMatchArray(['rating' => 7, 'watched' => true]);
    $restored = $pair->write('DELETE', 'cycles.destroy', data: ['cycle' => 2]);
    expect($restored['cards'][0])->toBe($first['cards'][0])
        ->and($restored['cards'][3]['rating'])->toBe(7);
});

test('a second tab settling the first gap during a provider fetch never causes a replay', function (bool $skip) {
    $advanced = false;
    $pair = SeriesPair::create(onFetch: function () use (&$pair, &$advanced, $skip) {
        if (! $advanced) {
            $advanced = true;
            $action = $skip ? app(DropAttempt::class) : app(MarkWatched::class);
            $action->execute($pair->user, $pair->trees['comic'][1], WatchedAt::now());
        }
    });
    $url = route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']);
    $this->actingAs($pair->user)->postJson($url, ['watched_at' => 'release', 'next_issue' => true])
        ->assertCreated()->assertJsonPath('data.ref', '42:23')
        ->assertJsonPath('states.comic:42.watchedEpisodes', $skip ? 1 : 2)
        ->assertJsonPath('states.comic:42.skippedEpisodes', $skip ? 1 : 0);
    expect(Play::query()->orderBy('id')->pluck('media_item_id')->all())->toBe([$pair->trees['comic'][1]->id, $pair->trees['comic'][2]->id])
        ->and(Play::query()->latest('id')->first()->watched_at->toDateString())->toBe('2020-02-01');
})->with(['skip' => true, 'read' => false]);

test('a release is recorded on the local calendar day without a future timestamp', function (string $timezone, string $release) {
    $pair = SeriesPair::create($release);
    $pair->user->forceFill(['preferences' => ['timezone' => $timezone]])->save();
    $pair->mark(1, 'release');
    foreach (Play::query()->get() as $play) {
        expect($play->watched_at->setTimezone($timezone)->toDateString())->toBe($release)
            ->and($play->watched_at->isFuture())->toBeFalse();
    }
})->with([['Pacific/Kiritimati', '2026-10-11'], ['America/Los_Angeles', '2026-10-10']]);

test('a bulk request preserves a concurrent skip and an earlier dated read while fetching covers', function () {
    $clicked = false;
    $pair = SeriesPair::create(onFetch: function () use (&$pair, &$clicked) {
        if (! $clicked) {
            $clicked = true;
            app(DropAttempt::class)->execute($pair->user, $pair->trees['comic'][2], WatchedAt::now());
            app(MarkWatched::class)->execute($pair->user, $pair->trees['comic'][4], WatchedAt::now());
        }
    });
    $url = route('ui.media.plays.store', ['type' => 'comic', 'ref' => '42']);
    $this->actingAs($pair->user)->postJson($url, ['watched_at' => 'release', 'all_issues' => true])
        ->assertCreated()->assertJsonPath('meta.created', 2)
        ->assertJsonPath('states.comic:42.watchedEpisodes', 3)
        ->assertJsonPath('states.comic:42.skippedEpisodes', 1)
        ->assertJsonPath('states.comic:42.watched', true);
    expect(Play::query()->count())->toBe(4)
        ->and(Play::query()->historyOf($pair->user, $pair->trees['comic'][4])->sole()->watched_at->toDateString())->toBe(today()->toDateString());
});
