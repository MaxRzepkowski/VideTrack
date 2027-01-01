<?php

use App\Integrations\OutgoingWebhooks\WebhookEventGroup;
use App\Models\MediaItem;
use App\Models\OutgoingWebhook;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\OutgoingWebhookFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

test('a play written as unknown answers without a date, in the state and in the history', function (bool $mcp) {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];

    if ($mcp) {
        mcpTool('mark_watched', $at + ['watched_at' => 'unknown'])->assertJsonPath('result.isError', false);
    } else {
        $this->postJson(route('api.v1.media.plays.store', $at), ['watched_at' => 'unknown'])
            ->assertCreated()
            ->assertJsonPath("states.movie:{$movie->provider_ref}.watched", true)
            ->assertJsonPath("states.movie:{$movie->provider_ref}.watchedAt", null);
    }

    expect($user->plays()->sole()->watched_at)->toBeNull();

    $this->getJson(route('api.v1.media.plays.index', $at))
        ->assertOk()
        ->assertJsonPath('data.0.outcome', 'completed')
        ->assertJsonPath('data.0.watchedAt', null);
})->with(['API' => false, 'MCP' => true]);

test('a drop written as unknown answers without a date', function (bool $mcp) {
    $user = apiUser();
    $movie = MediaItem::factory()->movie()->create();
    $at = ['type' => 'movie', 'ref' => $movie->provider_ref];
    $drop = ['status' => 'dropped', 'dropped_at' => 'unknown'];

    if ($mcp) {
        mcpTool('set_status', $at + $drop)->assertJsonPath('result.isError', false);
    } else {
        $this->putJson(route('api.v1.media.status.update', $at), $drop)
            ->assertOk()
            ->assertJsonPath("states.movie:{$movie->provider_ref}.status", 'dropped')
            ->assertJsonPath("states.movie:{$movie->provider_ref}.droppedAt", null);
    }

    expect($user->plays()->sole()->watched_at)->toBeNull();
})->with(['API' => false, 'MCP' => true]);

test('the history lists what has no date last, and a bare day from its start on the viewer\'s calendar', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    Sanctum::actingAs($user, ['read']);
    $movie = MediaItem::factory()->movie()->create();
    Play::factory()->for($user)->for($movie, 'mediaItem')->onDay('2026-02-01')->create();
    Play::factory()->for($user)->for($movie, 'mediaItem')->create(['watched_at' => null]);
    projectLibrary($user);

    foreach ([route('api.v1.media.plays.index', ['type' => 'movie', 'ref' => $movie->provider_ref]), route('api.v1.media.history.index', ['type' => 'movie', 'ref' => $movie->provider_ref])] as $url) {
        $times = $this->getJson($url)->assertOk()->collect('data')->pluck('watchedAt')->all();

        expect($times)->toHaveCount(2)
            ->and(CarbonImmutable::parse($times[0])->equalTo('2026-02-01T00:00:00+01:00'))->toBeTrue()
            ->and($times[1])->toBeNull();
    }
});

test('a webhook hears of a viewing without a date', function () {
    Http::fake([OutgoingWebhookFactory::URL => Http::response(null, 204)]);
    $webhook = OutgoingWebhook::factory()->listeningTo([WebhookEventGroup::Activity])->create();
    $movie = MediaItem::factory()->movie()->create();
    Sanctum::actingAs($webhook->user, ['read', 'write']);

    $this->postJson(route('api.v1.media.plays.store', ['type' => 'movie', 'ref' => $movie->provider_ref]), ['watched_at' => 'unknown'])->assertCreated();

    Http::assertSent(fn (Request $request): bool => $request['type'] === 'play.recorded'
        && array_key_exists('watchedAt', $request['data']['plays'][0])
        && $request['data']['plays'][0]['watchedAt'] === null);
});
