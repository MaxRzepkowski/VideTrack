<?php

use App\Enums\MediaUserStatus;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;

test('reopening requires the latest completion even when two entries have the same date', function (string $status) {
    enableGamesModule();
    $user = apiUser();
    $game = MediaItem::factory()->game()->create();
    $url = route('api.v1.media.status.update', ['type' => 'game', 'ref' => $game->provider_ref]);
    $plays = Play::factory()->for($user)->for($game, 'mediaItem')->onDay('2026-04-01');
    $seen = $plays->create(['amount' => 60]);
    $latest = $plays->create(['amount' => 90]);
    projectLibrary($user);

    $this->putJson($url, ['status' => $status])->assertUnprocessable()->assertJsonValidationErrors('play_id');
    $this->putJson($url, ['status' => $status, 'play_id' => $seen->id])->assertUnprocessable()->assertJsonValidationErrors('play_id');

    expect(Play::query()->newestFirst()->pluck('amount', 'id')->all())->toBe([$latest->id => 90, $seen->id => 60])
        ->and(MediaUserState::exists())->toBeFalse();

    $this->putJson($url, ['status' => $status, 'play_id' => $latest->id])
        ->assertOk()
        ->assertJsonPath('data.state.status', $status)
        ->assertJsonPath('data.state.progress', 90);

    expect(Play::sole()->id)->toBe($seen->id);
})->with(['on_hold', 'in_progress']);

test('set_status cannot reopen a completion after another attempt has started', function () {
    enableGamesModule();
    $user = apiUser();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];
    $completion = Play::factory()->for($user)->for($game, 'mediaItem')->create(['amount' => 90]);
    projectLibrary($user);

    $id = mcpTool('get_history', $at)->json('result.structuredContent.data.0.id');
    $hold = $at + ['status' => 'on_hold'];
    mcpRefusal(mcpTool('set_status', $hold));

    $this->putJson(route('api.v1.media.progress.update', $at), ['add' => 15])->assertOk();
    mcpRefusal(mcpTool('set_status', $hold + ['play_id' => $id]));

    expect(Play::sole()->id)->toBe($completion->id)
        ->and(MediaUserState::sole())->status->toBe(MediaUserStatus::InProgress)->progress->toBe(15);

    $this->putJson(route('api.v1.media.status.update', $at), ['status' => null, 'discard_progress' => true])->assertOk();
    mcpTool('set_status', $hold + ['play_id' => $id])
        ->assertJsonPath('result.structuredContent.data.state.status', 'on_hold')
        ->assertJsonPath('result.structuredContent.data.state.progress', 90);
});

test('a stale or foreign completion cannot undo a drop', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $url = route('ui.media.status.update', ['type' => 'movie', 'ref' => $movie->provider_ref]);
    $plays = Play::factory()->for($movie, 'mediaItem');
    $foreign = $plays->create();
    $seen = $plays->for($user)->onDay('2026-04-01')->create();
    $drop = $plays->for($user)->dropped()->onDay('2026-05-01')->create();
    projectEveryLibrary();

    $this->actingAs($user);
    $this->putJson($url, ['play_id' => $seen->id])->assertUnprocessable()->assertJsonValidationErrors('play_id');
    $this->putJson($url, ['status' => 'on_hold', 'play_id' => $seen->id])->assertUnprocessable()->assertJsonValidationErrors('play_id');
    $this->putJson($url, ['status' => 'on_hold', 'play_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('play_id');

    expect(Play::query()->historyOf($user, $movie)->pluck('id')->all())->toBe([$drop->id, $seen->id])
        ->and(UndoneDrop::exists())->toBeFalse()
        ->and(MediaUserState::exists())->toBeFalse();
});
