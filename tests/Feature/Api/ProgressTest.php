<?php

use App\Enums\MediaUserStatus;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;

test('an ambiguous or empty progress update leaves a dropped attempt closed', function (array $change) {
    enableGamesModule();
    $user = apiUser();
    $game = MediaItem::factory()->game()->create();
    $drop = Play::factory()->dropped()->create(['user_id' => $user->id, 'media_item_id' => $game->id, 'amount' => 60]);
    projectLibrary($user);

    $this->putJson(route('api.v1.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), $change)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['add', 'set']);

    expect(Play::sole())->id->toBe($drop->id)->outcome->toBe($drop->outcome)->amount->toBe(60)
        ->and(MediaUserState::exists())->toBeFalse();
})->with([
    'two operations' => [['add' => 15, 'set' => 240]],
    'no operation' => [[]],
    'only null' => [['add' => null, 'set' => null]],
]);

test('a progress update takes one amount, including zero for an absolute correction', function (array $change, int $expected) {
    enableGamesModule();
    $user = apiUser();
    $game = MediaItem::factory()->game()->create();
    $state = MediaUserState::factory()->create(['user_id' => $user->id, 'media_item_id' => $game->id, 'progress' => 60]);
    projectLibrary($user);

    $this->putJson(route('api.v1.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), $change)
        ->assertOk()
        ->assertJsonPath('data.state.progress', $expected);

    expect($state->refresh()->progress)->toBe($expected);
})->with([
    'add a session' => [['add' => 15], 75],
    'clear the counter' => [['set' => 0], 0],
    'no correction' => [['add' => 15, 'set' => null], 75],
    'no session' => [['add' => null, 'set' => 30], 30],
]);

test('the UI cannot add a session and reset a paused counter together', function () {
    enableGamesModule();
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $state = MediaUserState::factory()->onHold()->create(['user_id' => $user->id, 'media_item_id' => $game->id, 'progress' => 60]);
    projectLibrary($user);

    $this->actingAs($user)
        ->putJson(route('ui.media.progress.update', ['type' => 'game', 'ref' => $game->provider_ref]), ['add' => 15, 'set' => 0])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['add', 'set']);

    expect($state->refresh())->status->toBe(MediaUserStatus::OnHold)->progress->toBe(60);
});

test('log_progress relays the choice of operation and accepts a zero total', function () {
    enableGamesModule();
    apiUser();
    $game = MediaItem::factory()->game()->create();
    $at = ['type' => 'game', 'ref' => $game->provider_ref];

    expect(mcpRefusal(mcpTool('log_progress', $at)))->toContain('add', 'set')
        ->and(mcpRefusal(mcpTool('log_progress', $at + ['add' => 15, 'set' => 240])))->toContain('add', 'set')
        ->and(MediaUserState::exists())->toBeFalse();

    mcpTool('log_progress', $at + ['add' => 15, 'set' => null])->assertJsonPath('result.structuredContent.data.state.progress', 15);
    mcpTool('log_progress', $at + ['add' => null, 'set' => 0])->assertJsonPath('result.structuredContent.data.state.progress', 0);
});
