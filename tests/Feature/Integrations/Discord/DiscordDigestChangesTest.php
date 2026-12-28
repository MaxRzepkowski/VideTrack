<?php

use App\Actions\Media\SendMediaNotification;
use App\Actions\Users\UpdateChannel;
use App\Integrations\Discord\DiscordChannel;
use App\Models\User;
use App\Notifications\Channels\ChannelMode;
use App\Notifications\Channels\Data\ChannelSettings;
use App\Notifications\MediaEventPayload;
use App\Notifications\MediaEventType;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('a split digest keeps only sent entries when settings change during a request', function (string $change, int $after) {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    $send = app(SendMediaNotification::class);
    $titles = [];

    foreach (range(1, 25) as $number) {
        $title = sprintf('Film %02d ', $number).str_repeat('A', 100);
        $titles[] = $title;
        $send->execute($user, premiereEvent($title, "tmdb:{$number}"));
    }

    // Written last, listed first. A count of sent rows in inbox order
    // would repeat the show and skip one film.
    $titles[] = 'Opening Show';
    $send->execute($user, new MediaEventPayload(
        type: MediaEventType::Premiere,
        key: 'premiere:show:1',
        media: ['type' => 'show', 'ref' => 'tmdb:1', 'title' => 'Opening Show'],
        date: today()->toDateString(),
    ));

    $newAddress = 'https://discord.com/api/webhooks/3/c';
    $sent = [];
    Http::fake(['discord.com/*' => function (Request $request) use (&$sent, $channel, $change, $after, $newAddress) {
        $sent[] = $request['content'] ?? $request['embeds'][0]['title'];
        if (count($sent) === $after) {
            $settings = match ($change) {
                'instant' => new ChannelSettings(null, ChannelMode::Instant, null, null),
                'address' => new ChannelSettings(null, null, null, [DiscordChannel::WEBHOOK => $newAddress]),
                'disabled' => new ChannelSettings(null, null, false, null),
            };
            app(UpdateChannel::class)->execute($channel, null, $settings);
        }

        return Http::response(null, 204);
    }]);

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();

    if ($change === 'instant') {
        Http::assertSent(fn (Request $request) => isset($request['embeds']));
    } else {
        Http::assertSentCount($after);
        if ($change === 'disabled') {
            app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, null, true, null));
        }
    }

    runChannelDigests();
    runChannelDigests();

    if ($change === 'address') {
        Http::assertSent(fn (Request $request) => $request->url() === $newAddress);
    }

    $combined = implode("\n", $sent);
    expect($sent[0])->toContain('Opening Show');

    foreach ($titles as $title) {
        expect(substr_count($combined, $title))->toBe(1);
    }

    $this->assertDatabaseCount('notification_channel_deliveries', count($titles));
})->with([['instant', 1], ['address', 1], ['instant', 2], ['disabled', 1]]);
