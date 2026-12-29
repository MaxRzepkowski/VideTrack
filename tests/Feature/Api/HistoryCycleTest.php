<?php

use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use App\Models\WatchCycle;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
    $this->reader = apiUser();
    Http::fake(['*/volume/*' => Http::response(['status_code' => 102])]);
});

test('a later first issue returns a camel case confirmation count without saving a play', function () {
    $volume = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 2]]);
    foreach ([1, 2] as $position) {
        MediaItem::factory()->comic()->create([
            'type' => 'issue', 'parent_id' => $volume->id, 'provider_ref' => "42:$position",
            'number' => $position, 'metadata' => ['issueNumber' => (string) $position], 'refreshed_at' => now(),
        ]);
    }

    $this->postJson(route('api.v1.media.plays.store', ['type' => 'issue', 'ref' => '42:2']), ['watched_at' => 'now', 'ask_earlier' => true])
        ->assertConflict()->assertJsonPath('meta', ['earlierIssues' => 1]);
    expect($this->reader->plays()->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('clearing an entire legacy volume needs no catalog or issue list', function (bool $discard, string $status) {
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $target = ['type' => $series->type, 'ref' => $series->provider_ref];
    if ($status === 'completed') {
        Play::factory()->for($this->reader)->for($series, 'mediaItem')->create(['amount' => 4]);
    } else {
        MediaUserState::factory()->for($this->reader)->for($series, 'mediaItem')->create(['status' => $status, 'progress' => 2]);
    }
    projectLibrary($this->reader);

    $response = $discard
        ? $this->putJson(route('api.v1.media.status.update', $target), ['status' => null, 'discard_progress' => true, 'cycle' => 1])
        : $this->deleteJson(route('api.v1.media.plays.destroy', $target), ['cycle' => 1]);

    $response->assertOk()->assertJsonPath('data.state.watched', false)->assertJsonPath('data.state.inProgress', false);
    expect($this->reader->plays()->exists())->toBeFalse()
        ->and($this->reader->mediaStates()->exists())->toBeFalse()
        ->and($series->children()->exists())->toBeFalse();
    Http::assertNothingSent();
})->with([false, true])->with(['in_progress', 'on_hold', 'completed']);

test('a late clear cannot cross the start or cancellation of a rewatch', function (string $type) {
    if ($type === 'show') {
        $series = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
        $part = episodeOf($series, 1, 1);
    } else {
        $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 1]]);
        $part = MediaItem::factory()->comic()->create([
            'type' => 'issue', 'parent_id' => $series->id, 'provider_ref' => '42:100', 'number' => 1, 'metadata' => ['issueNumber' => '0'],
        ]);
    }
    $target = ['type' => $series->type, 'ref' => $series->provider_ref];
    $first = Play::factory()->for($this->reader)->for($part, 'mediaItem')->create(['watched_at' => now()->subDay()]);
    $cycle = WatchCycle::factory()->for($this->reader)->for($series, 'mediaItem')->create();
    $later = Play::factory()->for($this->reader)->for($part, 'mediaItem')->create(['watch_cycle_id' => $cycle->id]);
    projectLibrary($this->reader);

    $rejectLateClear = function (int $expected) use ($target, $part) {
        foreach ([$target, ['type' => $part->type, 'ref' => $part->provider_ref]] as $position) {
            $this->deleteJson(route('api.v1.media.plays.destroy', $position), ['cycle' => $expected])
                ->assertUnprocessable()->assertJsonValidationErrors('cycle');
        }
        $this->putJson(route('api.v1.media.status.update', $target), ['status' => null, 'discard_progress' => true, 'cycle' => $expected])
            ->assertUnprocessable()->assertJsonValidationErrors('cycle');
    };

    $rejectLateClear(1);
    expect($later->fresh())->not->toBeNull();
    $this->deleteJson(route('api.v1.media.cycles.destroy', $target), ['cycle' => $cycle->number])->assertOk();
    $rejectLateClear($cycle->number);
    expect($this->reader->plays()->sole()->id)->toBe($first->id);
    Http::assertNothingSent();
})->with(['comic', 'show']);

test('only the cycle of this user and series confirms a destructive change', function (string $operation) {
    $series = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $target = ['type' => $series->type, 'ref' => $series->provider_ref];
    $otherSeries = makeShowTree([1 => ['2020-01-01']]);
    $active = WatchCycle::factory()->for($this->reader)->for($series, 'mediaItem')->create();
    $otherUserCycle = WatchCycle::factory()->for(User::factory())->for($series, 'mediaItem')->create();
    $otherSeriesCycle = WatchCycle::factory()->for($this->reader)->for($otherSeries, 'mediaItem')->create();
    $play = Play::factory()->dropped()->for($this->reader)->for($series, 'mediaItem')->create(['watch_cycle_id' => $active->id]);
    projectEveryLibrary();

    $this->getJson(route('api.v1.media.cycles.index', $target))
        ->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.number', 2)->assertJsonPath('data.0.cycleId', $active->id)
        ->assertJsonPath('data.1.number', 1)->assertJsonMissingPath('data.1.cycleId');

    $send = function (int $id) use ($operation, $target) {
        $fields = ['cycle' => 2, 'cycle_id' => $id];

        return match ($operation) {
            'cancel' => $this->deleteJson(route('api.v1.media.cycles.destroy', $target), $fields),
            'clear' => $this->deleteJson(route('api.v1.media.plays.destroy', $target), $fields),
            'discard' => $this->putJson(route('api.v1.media.status.update', $target), $fields + ['status' => null, 'discard_progress' => true]),
        };
    };

    foreach ([$otherUserCycle, $otherSeriesCycle] as $foreign) {
        $send($foreign->id)->assertUnprocessable()->assertJsonValidationErrors(['cycle' => __('media.history_changed_reload')]);
        expect($play->fresh())->not->toBeNull()->and($active->fresh())->not->toBeNull();
    }

    $response = $send($active->id)->assertOk();
    if ($operation === 'cancel') {
        $response->assertJsonPath('data.state.cycle', 1)->assertJsonMissingPath('data.state.cycleId');
    } else {
        $response->assertJsonPath('data.state.cycle', 2)->assertJsonPath('data.state.cycleId', $active->id);
    }
    expect($play->fresh())->toBeNull()
        ->and($otherUserCycle->fresh())->not->toBeNull()
        ->and($otherSeriesCycle->fresh())->not->toBeNull();
    Http::assertNothingSent();
})->with(['cancel', 'clear', 'discard']);

test('a cycle id is a positive integer accompanying an explicit cycle', function () {
    $target = ['type' => 'comic', 'ref' => '42'];
    $invalid = [['cycle_id' => 42], ['cycle' => 1, 'cycle_id' => 42]];
    foreach ([0, -1, 1.5, 'first', null] as $id) {
        $invalid[] = ['cycle' => 2, 'cycle_id' => $id];
    }
    foreach ($invalid as $fields) {
        $this->deleteJson(route('api.v1.media.cycles.destroy', $target), $fields)
            ->assertUnprocessable()->assertJsonValidationErrors('cycle_id');
        $this->deleteJson(route('api.v1.media.plays.destroy', $target), $fields)
            ->assertUnprocessable()->assertJsonValidationErrors('cycle_id');
        $this->putJson(route('api.v1.media.status.update', $target), $fields + ['status' => null, 'discard_progress' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('cycle_id');
    }
    Http::assertNothingSent();
});

test('a cycle is positive and only accompanies deletion or discarding progress', function () {
    $target = ['type' => 'comic', 'ref' => '42'];
    $status = route('api.v1.media.status.update', $target);
    foreach ([0, -1, 1.5, 'first', null] as $cycle) {
        $this->deleteJson(route('api.v1.media.plays.destroy', $target), ['cycle' => $cycle])
            ->assertUnprocessable()->assertJsonValidationErrors('cycle');
        $this->putJson($status, ['status' => null, 'discard_progress' => true, 'cycle' => $cycle])
            ->assertUnprocessable()->assertJsonValidationErrors('cycle');
    }
    foreach ([['status' => null], ['status' => null, 'discard_progress' => false], ['status' => 'on_hold', 'discard_progress' => true]] as $fields) {
        $this->putJson($status, $fields + ['cycle' => 1])->assertUnprocessable()->assertJsonValidationErrors('cycle');
    }
    Http::assertNothingSent();
});
