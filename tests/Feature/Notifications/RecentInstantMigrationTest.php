<?php

use App\Actions\Media\SendMediaNotification;
use App\Integrations\Discord\DiscordChannel;
use App\Models\User;
use App\Notifications\Channels\ChannelMode;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('a channel switched after the upgrade does not repeat instant deliveries from before it', function () {
    instanceTimezone('UTC');
    $this->travelTo('2026-07-22 07:00:00');
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, ChannelMode::Instant);
    $daily = discordChannel($user, webhook: 'https://discord.com/api/webhooks/2/b');
    $send = app(SendMediaNotification::class);
    $send->execute($user, premiereEvent('Earlier', 'tmdb:1'));
    Http::assertSentCount(1);

    // The old instance drained the instant queue before the receipts table existed.
    DB::table('notification_channel_deliveries')->delete();
    $migration = require database_path('migrations/2026_12_28_000021_keep_recent_instant_deliveries.php');
    $migration->up();
    expect(DB::table('notification_channel_deliveries')->pluck('notification_channel_id')->all())->toBe([$channel->id]);

    $channel->update(['mode' => ChannelMode::Digest]);
    $send->execute($user, premiereEvent('Later', 'tmdb:2'));
    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => $request->url() === DISCORD_WEBHOOK
        && str_contains(($request['content'] ?? ''), 'Later') && ! str_contains(($request['content'] ?? ''), 'Earlier'));
    Http::assertSent(fn (Request $request) => $request->url() === $daily->config[DiscordChannel::WEBHOOK]
        && str_contains(($request['content'] ?? ''), 'Later') && str_contains(($request['content'] ?? ''), 'Earlier'));
});
