<?php

use App\Enums\PlayOutcome;
use App\Library\Events\PlayRecorded;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use Illuminate\Support\Facades\Event;

test('retrying a drop changes only the identified completion once, even when its date moves it behind another viewing', function (bool $mcp, string $date, string $expected) {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create(['release_date' => '2025-01-01']);
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];
    $position = ['user_id' => $user->id, 'media_item_id' => $movie->id];
    $first = Play::factory()->create($position + ['watched_at' => '2026-03-01'])->refresh();
    $last = Play::factory()->create($position + ['watched_at' => '2026-04-01']);
    projectLibrary($user);

    $recorded = collect();
    Event::listen(PlayRecorded::class, fn (PlayRecorded $event) => $recorded->push($event->plays[0]->playId));
    $drop = ['status' => 'dropped', 'dropped_at' => $date, 'play_id' => $last->id];

    for ($i = 0; $i < 2; $i++) {
        if ($mcp) {
            mcpTool('set_status', $at + $drop)->assertJsonPath('result.isError', false);
        } else {
            $this->putJson(route('api.v1.media.status.update', $at), $drop)->assertOk();
        }

        $history = Play::query()->orderByDesc('id')->get();
        expect($history->pluck('id')->all())->toBe([$last->id, $first->id])
            ->and($history->pluck('outcome')->all())->toBe([PlayOutcome::Dropped, PlayOutcome::Completed])
            ->and($history->first()->watched_at->toDateString())->toBe($expected)
            ->and($history->last()->getAttributes())->toBe($first->getRawOriginal())
            ->and($recorded->all())->toBe([$last->id]);
    }
})->with(['API' => false, 'MCP' => true])->with([
    'earlier than both' => ['2026-02-01', '2026-02-01'],
    'same time' => ['2026-03-01', '2026-03-01'],
    'still last' => ['2026-03-15', '2026-03-15'],
    'release day' => ['release', '2025-01-01'],
]);

test('a drop without an entry id cannot rewrite a completion on either request', function (bool $mcp) {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];
    $position = ['user_id' => $user->id, 'media_item_id' => $movie->id];
    Play::factory()->create($position + ['watched_at' => '2026-03-01']);
    Play::factory()->create($position + ['watched_at' => '2026-04-01']);
    projectLibrary($user);
    $history = fn () => Play::query()->newestFirst()->get()->toArray();
    $before = $history();
    Event::fake([PlayRecorded::class]);

    $drop = ['status' => 'dropped', 'dropped_at' => '2026-02-01'];
    for ($i = 0; $i < 2; $i++) {
        if ($mcp) {
            expect(mcpRefusal(mcpTool('set_status', $at + $drop)))->toBe(__('media.history_changed_reload'));
        } else {
            $this->putJson(route('api.v1.media.status.update', $at), $drop)
                ->assertUnprocessable()->assertJsonValidationErrors('play_id');
        }

        expect($history())->toBe($before);
        Event::assertNotDispatched(PlayRecorded::class);
    }
})->with(['API' => false, 'MCP' => true]);

test('a new viewing in another tab stops a drop even at the same time', function (string $date, bool $hasHistory) {
    $this->actingAs(User::factory()->create());
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];
    $add = fn (string $day) => $this->postJson(route('ui.media.plays.store', $at), ['watched_at' => $day])->assertCreated();
    if ($hasHistory) {
        $add('2026-03-01');
        $add('2026-04-01');
    }

    $seen = $this->getJson(route('ui.media.plays.index', $at))->assertOk()->json('data.0');
    $add($date);
    $before = Play::query()->newestFirst()->get()->toArray();

    $this->putJson(route('ui.media.status.update', $at), [
        'status' => 'dropped',
        'dropped_at' => $seen['watchedAt'] ?? 'now',
        ...($seen === null ? [] : ['play_id' => $seen['id']]),
    ])->assertUnprocessable()->assertJsonValidationErrors(['play_id' => __('media.history_changed_reload')]);

    expect(Play::query()->newestFirst()->get()->toArray())->toBe($before);
})->with([
    'later' => ['2026-05-01', true],
    'tie' => ['2026-04-01', true],
    'first viewing' => ['2026-05-01', false],
]);

test('a drop closes a new session beside the previous attempt at the same time', function () {
    enableGamesModule();
    $user = apiUser();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];
    $position = ['user_id' => $user->id, 'media_item_id' => $game->id];
    $first = Play::factory()->create($position + ['watched_at' => '2026-03-01', 'amount' => 80]);
    MediaUserState::factory()->onHold()->create($position + ['progress' => 15]);
    projectLibrary($user);

    $status = route('api.v1.media.status.update', $at);
    $this->putJson($status, ['status' => 'dropped', 'play_id' => $first->id])
        ->assertUnprocessable()->assertJsonValidationErrors('play_id');
    expect(Play::sole()->outcome)->toBe(PlayOutcome::Completed)
        ->and(MediaUserState::sole()->progress)->toBe(15);

    $this->putJson($status, ['status' => 'dropped', 'dropped_at' => '2026-03-01'])->assertOk();
    $latest = Play::query()->newestFirst()->firstOrFail();
    expect($latest->id)->toBeGreaterThan($first->id)
        ->and($latest->outcome)->toBe(PlayOutcome::Dropped)
        ->and($latest->amount)->toBe(15)
        ->and(MediaUserState::exists())->toBeFalse();

    $this->putJson($status, ['status' => null])->assertOk();
    expect(Play::sole()->id)->toBe($first->id)
        ->and(MediaUserState::sole()->progress)->toBe(15);
});

test('a drop id is scoped to the viewer and the title, even when the target is missing', function () {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $foreign = Play::factory()->dropped()->create(['media_item_id' => $movie->id]);
    $other = Play::factory()->dropped()->create(['user_id' => $user->id]);
    projectEveryLibrary();

    $status = fn (string $ref) => route('api.v1.media.status.update', ['type' => 'movie', 'ref' => $ref]);
    $drop = fn (int $id) => ['status' => 'dropped', 'play_id' => $id];
    $this->putJson($status($movie->provider_ref), $drop($foreign->id))->assertUnprocessable()->assertJsonValidationErrors('play_id');
    $this->putJson($status($movie->provider_ref), $drop($other->id))->assertUnprocessable()->assertJsonValidationErrors('play_id');
    $this->putJson($status('999999999'), $drop($other->id))->assertUnprocessable()->assertJsonValidationErrors('play_id');

    expect(Play::count())->toBe(2);
});

test('a separate historical attempt can be dated before the latest viewing', function (bool $mcp) {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];
    $viewing = Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-03-01']);
    projectLibrary($user);

    $attempt = ['status' => 'dropped', 'watched_at' => '2026-02-01'];
    if ($mcp) {
        mcpTool('start_over', $at + $attempt)->assertJsonPath('result.isError', false);
    } else {
        $this->postJson(route('api.v1.media.attempts.store', $at), $attempt)->assertCreated();
    }

    $history = Play::query()->newestFirst()->get();
    expect($history->first()->id)->toBe($viewing->id)
        ->and($history->pluck('outcome')->all())->toBe([PlayOutcome::Completed, PlayOutcome::Dropped])
        ->and($history->last()->watched_at->toDateString())->toBe('2026-02-01');
})->with(['API' => false, 'MCP' => true]);

test('a drop in a new viewing cycle is independent of the dates in the previous one', function () {
    $user = apiUser();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-02']]);
    $position = ['user_id' => $user->id, 'media_item_id' => $show->id];
    $first = Play::factory()->dropped()->create($position + ['watched_at' => '2026-03-01']);
    $cycle = WatchCycle::factory()->create($position);
    projectLibrary($user);

    $url = route('api.v1.media.status.update', ['type' => 'show', 'ref' => $show->provider_ref]);
    $this->putJson($url, ['status' => 'dropped', 'play_id' => $first->id])->assertUnprocessable()->assertJsonValidationErrors('play_id');
    $this->putJson($url, ['status' => 'dropped', 'dropped_at' => '2026-02-01'])->assertOk();

    expect(Play::query()->inCycle($cycle->id)->sole()->watched_at->toDateString())->toBe('2026-02-01')
        ->and(Play::query()->inCycle(null)->sole()->watched_at->toDateString())->toBe('2026-03-01');
});
