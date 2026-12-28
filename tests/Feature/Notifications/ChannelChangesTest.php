<?php

use App\Actions\Media\SendMediaNotification;
use App\Actions\Users\RemoveChannel;
use App\Actions\Users\UpdateChannel;
use App\Integrations\Discord\DiscordChannel;
use App\Jobs\DeliverChannelMessage;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\Channels\ChannelMessages;
use App\Notifications\Channels\ChannelMode;
use App\Notifications\Channels\ChannelRegistry;
use App\Notifications\Channels\DailyDigests;
use App\Notifications\Channels\Data\ChannelSettings;
use App\Support\Delivery\DeliveryAnswer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function changeDestination(NotificationChannel $channel): void
{
    app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, null, null, [
        DiscordChannel::WEBHOOK => 'https://discord.com/api/webhooks/3/c',
    ]));
}

test('the next digest respects changes made while another channel is sending', function (string $change) {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    discordChannel($user);
    $later = discordChannel($user, webhook: 'https://discord.com/api/webhooks/2/b');
    app(SendMediaNotification::class)->execute($user, premiereEvent());

    Http::fake(['discord.com/*' => function (Request $request) use ($later, $change) {
        if ($request->url() === DISCORD_WEBHOOK) {
            match ($change) {
                'removed' => app(RemoveChannel::class)->execute($later),
                'disabled' => app(UpdateChannel::class)->execute($later, null, new ChannelSettings(null, null, false, null)),
                'address' => changeDestination($later),
            };
        }

        return Http::response(null, 204);
    }]);

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();

    Http::assertSentCount(1);
    runChannelDigests();
    Http::assertSentCount($change === 'address' ? 2 : 1);

    if ($change === 'address') {
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/3/') && str_contains($request['content'], '[Dune]'));
    }
})->with(['removed', 'disabled', 'address']);

test('an instant message follows the same channel to its current address exactly once', function () {
    Queue::fake([DeliverChannelMessage::class]);
    Http::fake();
    $user = User::factory()->create();
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = serialize(Queue::pushed(DeliverChannelMessage::class)->sole());
    changeDestination($channel);
    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));

    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/3/'));
});

test('the answer for an old address cannot become the failure of its replacement', function (ChannelMode $mode) {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, $mode);
    Http::fake(['discord.com/*' => function () use ($channel) {
        changeDestination($channel);

        return Http::response(null, 404);
    }]);

    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();

    Http::assertSentCount(1);
    expect($channel->refresh()->last_failure)->toBeNull();
})->with(ChannelMode::cases());

test('an unexpected digest failure is reported without stopping the next account or duplicating a possibly sent message', function () {
    $this->travelTo('2026-07-22 07:00:00');
    $first = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $later = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $broken = discordChannel($first);
    $working = discordChannel($later, webhook: 'https://discord.com/api/webhooks/2/b');
    foreach ([$first, $later] as $user) {
        app(SendMediaNotification::class)->execute($user, premiereEvent());
    }

    Exceptions::fake();
    Http::fake([
        DISCORD_WEBHOOK => fn () => throw new RuntimeException('Unexpected driver failure'),
        'discord.com/api/webhooks/2/*' => Http::response(null, 204),
    ]);
    $this->travelTo('2026-07-22 08:00:00');
    $run = app(DailyDigests::class)->send();
    runChannelDigests();

    Exceptions::assertReported(RuntimeException::class);
    expect($run->sent)->toBe(1)
        ->and($run->failed)->toBe(1)
        ->and($broken->refresh()->digest_sent_at)->not->toBeNull()
        ->and($broken->last_failure)->toBe(DeliveryAnswer::Unavailable)
        ->and($working->refresh()->digest_sent_at)->not->toBeNull();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/2/'));
});

test('turning off a channel during a split digest stops the remaining requests', function () {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    foreach (range(1, 25) as $number) {
        app(SendMediaNotification::class)->execute($user, premiereEvent(str_repeat('A', 100)." {$number}", "tmdb:{$number}"));
    }

    Http::fake(['discord.com/*' => function () use ($channel) {
        app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, null, false, null));

        return Http::response(null, 204);
    }]);

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();

    Http::assertSentCount(1);
    expect($channel->refresh()->enabled)->toBeFalse()
        ->and($channel->digest_sent_at)->toBeNull();
});

test('a later temporary refusal never repeats a digest part already delivered', function () {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    foreach (range(1, 25) as $number) {
        app(SendMediaNotification::class)->execute($user, premiereEvent(str_repeat('A', 100)." {$number}", "tmdb:{$number}"));
    }

    Http::fake(['discord.com/*' => Http::sequence()->push(null, 204)->push([], 429)]);
    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();
    runChannelDigests();

    Http::assertSentCount(2);
    expect($channel->refresh()->digest_sent_at)->not->toBeNull()
        ->and($channel->last_failure)->toBe(DeliveryAnswer::Throttled);
});

test('changing an address twice in the same second uses the current address only', function () {
    Queue::fake([DeliverChannelMessage::class]);
    Http::fake();
    $user = User::factory()->create();
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = serialize(Queue::pushed(DeliverChannelMessage::class)->sole());

    changeDestination($channel);
    app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, null, null, [
        DiscordChannel::WEBHOOK => DISCORD_WEBHOOK,
    ]));
    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === DISCORD_WEBHOOK);
});

function changeDeliveryMode(NotificationChannel $channel, ChannelMode $mode): void
{
    app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, $mode, null, null));
}

test('a queued instant message moves to the next digest only, even when its job runs again after switching back', function () {
    Queue::fake([DeliverChannelMessage::class]);
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = serialize(Queue::pushed(DeliverChannelMessage::class)->sole());

    changeDeliveryMode($channel, ChannelMode::Digest);
    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));
    Http::assertNothingSent();

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();
    changeDeliveryMode($channel, ChannelMode::Instant);
    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_contains($request['content'], '[Dune]'));
});

test('each digest skips only the notifications its own channel delivered instantly', function () {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $first = discordChannel($user, ChannelMode::Instant);
    $second = discordChannel($user, webhook: 'https://discord.com/api/webhooks/2/b');
    app(SendMediaNotification::class)->execute($user, premiereEvent());

    changeDeliveryMode($first, ChannelMode::Digest);
    app(SendMediaNotification::class)->execute($user->fresh(), premiereEvent('Arrival', 'tmdb:2'));

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => $request->url() === DISCORD_WEBHOOK && isset($request['content'])
        && str_contains($request['content'], '[Arrival]') && ! str_contains($request['content'], '[Dune]'));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/2/')
        && str_contains($request['content'], '[Arrival]') && str_contains($request['content'], '[Dune]'));
    expect($first->refresh()->digest_sent_at)->toEqual($second->refresh()->digest_sent_at);
});

test('switching a channel while an instant request is in flight does not send its entry twice', function () {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, ChannelMode::Instant);
    $switched = false;
    Http::fake(['discord.com/*' => function () use ($channel, &$switched) {
        if (! $switched) {
            $switched = true;
            changeDeliveryMode($channel, ChannelMode::Digest);
            $this->travelTo('2026-07-22 08:00:00');
            runChannelDigests();
        }

        return Http::response(null, 204);
    }]);

    app(SendMediaNotification::class)->execute($user, premiereEvent());
    runChannelDigests();
    Http::assertSentCount(1);
});

test('a temporarily refused instant message remains available for the next digest', function () {
    Queue::fake([DeliverChannelMessage::class]);
    Http::fake(['discord.com/*' => Http::sequence()->push([], 429)->push(null, 204)]);
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = serialize(Queue::pushed(DeliverChannelMessage::class)->sole());
    $attempt = unserialize($job)->withFakeQueueInteractions();
    $attempt->handle(app(ChannelRegistry::class), app(ChannelMessages::class));
    $attempt->assertReleased();

    changeDeliveryMode($channel, ChannelMode::Digest);
    $this->travelTo('2026-07-22 08:00:00');
    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));
    runChannelDigests();
    runChannelDigests();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => isset($request['content']) && str_contains($request['content'], '[Dune]'));
});

test('switching a digest to instant queues only pending entries and does not replay them on the next switch', function () {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();

    app(SendMediaNotification::class)->execute($user, premiereEvent('Arrival', 'tmdb:2'));
    changeDeliveryMode($channel, ChannelMode::Instant);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => isset($request['embeds']) && str_contains($request['embeds'][0]['title'], 'Arrival'));

    app(SendMediaNotification::class)->execute($user, premiereEvent('Alien', 'tmdb:3'));
    changeDeliveryMode($channel, ChannelMode::Digest);
    changeDeliveryMode($channel, ChannelMode::Instant);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => isset($request['embeds']) && str_contains($request['embeds'][0]['title'], 'Alien'));
});

test('an in-flight digest switched to instant passes along only a temporary failure', function (int $status, int $count) {
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    Http::fake(['discord.com/*' => function (Request $request) use ($channel, $status) {
        if (isset($request['content'])) {
            changeDeliveryMode($channel, ChannelMode::Instant);

            return Http::response(null, $status);
        }

        return Http::response(null, 204);
    }]);

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();
    Http::assertSentCount($count);
    expect($channel->refresh()->mode)->toBe(ChannelMode::Instant)
        ->and($channel->last_failure)->toBeNull();
})->with([[204, 1], [429, 2]]);

test('a queued message cannot follow a deleted channel or a change of owner', function (string $change) {
    Http::fake();
    Queue::fake([DeliverChannelMessage::class]);
    $user = User::factory()->create();
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = serialize(Queue::pushed(DeliverChannelMessage::class)->sole());

    if ($change === 'remove') {
        app(RemoveChannel::class)->execute($channel);
        discordChannel($user, ChannelMode::Instant);
    } else {
        $channel->update(['user_id' => User::factory()->create()->id]);
    }

    unserialize($job)->handle(app(ChannelRegistry::class), app(ChannelMessages::class));
    Http::assertNothingSent();
})->with(['remove', 'owner']);

test('a digest waits for an instant refusal still in flight and can then claim the entry', function () {
    Queue::fake([DeliverChannelMessage::class]);
    $this->travelTo('2026-07-22 07:59:59');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    Http::fake(['discord.com/*' => function (Request $request) use ($channel) {
        if (isset($request['embeds'])) {
            changeDeliveryMode($channel, ChannelMode::Digest);
            $this->travelTo('2026-07-22 08:00:00');
            runChannelDigests();
            expect($channel->refresh()->digest_sent_at)->toBeNull();

            return Http::response([], 429);
        }

        return Http::response(null, 204);
    }]);

    Queue::pushed(DeliverChannelMessage::class)->sole()->withFakeQueueInteractions()->handle(app(ChannelRegistry::class), app(ChannelMessages::class));
    runChannelDigests();
    runChannelDigests();
    Http::assertSentCount(2);
    expect($channel->refresh()->digest_sent_at)->not->toBeNull();
});

test('one receipt batch per channel covers a whole digest and expires with the channel or notification', function () {
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    $this->travelTo('2026-07-22 07:00:00');
    $channel->update(['digest_sent_at' => now()->subDay()]);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $this->travelTo('2026-07-22 08:00:00');
    $single = queriesRunBy(runChannelDigests(...));

    foreach (range(2, 10) as $number) {
        app(SendMediaNotification::class)->execute($user, premiereEvent("Film {$number}", "tmdb:{$number}"));
    }

    $this->travelTo('2026-07-23 08:00:00');
    $many = queriesRunBy(runChannelDigests(...));
    expectSameQueries($single, $many);

    $this->assertDatabaseCount('notification_channel_deliveries', 10);
    $user->notifications()->firstOrFail()->delete();
    $this->assertDatabaseCount('notification_channel_deliveries', 9);
    app(RemoveChannel::class)->execute($channel);
    $this->assertDatabaseCount('notification_channel_deliveries', 0);
});

test('an unexpected instant failure is reported and leaves other channels free to send', function () {
    Exceptions::fake();
    Http::fake([
        DISCORD_WEBHOOK => fn () => throw new RuntimeException('Unexpected driver failure'),
        'discord.com/api/webhooks/2/*' => Http::response(null, 204),
    ]);
    $user = User::factory()->create();
    $broken = discordChannel($user, ChannelMode::Instant);
    discordChannel($user, ChannelMode::Instant, 'https://discord.com/api/webhooks/2/b');

    app(SendMediaNotification::class)->execute($user, premiereEvent());
    Exceptions::assertReported(RuntimeException::class);
    expect($broken->refresh()->last_failure)->toBe(DeliveryAnswer::Unavailable);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/2/'));
});
