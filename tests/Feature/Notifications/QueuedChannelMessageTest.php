<?php

use App\Actions\Media\SendMediaNotification;
use App\Actions\Users\UpdateChannel;
use App\Integrations\Discord\DiscordChannel;
use App\Jobs\DeliverChannelMessage;
use App\Models\User;
use App\Notifications\Channels\ChannelMode;
use App\Notifications\Channels\Data\ChannelSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

test('a queued premiere uses the language, timezone and day at delivery', function () {
    instanceTimezone('UTC');
    Queue::fake([DeliverChannelMessage::class]);
    Http::fake(['discord.com/*' => Http::response(null, 204)]);

    $this->travelTo('2026-07-22 14:59:59');
    $user = User::factory()->create(['locale' => 'en', 'preferences' => ['timezone' => 'UTC']]);
    discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = serialize(Queue::pushed(DeliverChannelMessage::class)->sole());

    $user->forceFill(['locale' => 'pl', 'preferences' => ['timezone' => 'Asia/Tokyo']])->save();
    $this->travelTo('2026-07-22 15:00:00');
    app()->call([unserialize($job), 'handle']);

    Http::assertSent(fn (Request $request) => $request['embeds'][0]['title'] === 'Dune – premiera 22 lipca 2026');
    expect($job)->not->toContain('Dune');
});

test('changing the destination between the channel read and its reservation delivers once to the new address', function () {
    Queue::fake([DeliverChannelMessage::class]);
    Http::fake(['discord.com/*' => Http::response(null, 204)]);
    $user = User::factory()->create();
    $channel = discordChannel($user, ChannelMode::Instant);
    app(SendMediaNotification::class)->execute($user, premiereEvent());
    $job = Queue::pushed(DeliverChannelMessage::class)->sole();
    $address = 'https://discord.com/api/webhooks/2/b';

    $changed = false;
    DB::listen(function (QueryExecuted $query) use ($channel, $address, &$changed): void {
        if (! $changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"notification_channels"')) {
            $changed = true;
            app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, null, null, [DiscordChannel::WEBHOOK => $address]));
        }
    });
    app()->call([$job, 'handle']);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === $address);

    app()->call([$job, 'handle']);
    Http::assertSentCount(1);
});

test('a database queue failure rolls back the mode and every pending job for a complete retry', function () {
    config(['queue.default' => 'database']);
    $user = User::factory()->create();
    $channel = discordChannel($user);
    $send = app(SendMediaNotification::class);
    $send->execute($user, premiereEvent());
    $send->execute($user, premiereEvent('Arrival', 'tmdb:2'));

    $jobs = DB::table('jobs')->count();
    $enqueued = 0;
    DB::listen(function (QueryExecuted $query) use (&$enqueued): void {
        if (str_starts_with($query->sql, 'insert into "jobs"') && ++$enqueued === 2) {
            throw new RuntimeException('Queue interrupted.');
        }
    });
    $switch = fn () => app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, ChannelMode::Instant, null, null));

    expect($switch)->toThrow(RuntimeException::class, 'Queue interrupted.');
    expect($channel->fresh()->mode)->toBe(ChannelMode::Digest);
    $this->assertDatabaseCount('jobs', $jobs);

    $switch();
    expect($channel->fresh()->mode)->toBe(ChannelMode::Instant);
    $this->assertDatabaseCount('jobs', $jobs + 2);
});

test('a synchronous delivery waits for the mode change and inbox transactions to finish', function () {
    $user = User::factory()->create();
    $channel = discordChannel($user);
    $send = app(SendMediaNotification::class);
    $send->execute($user, premiereEvent());

    $level = DB::transactionLevel();
    $levels = [];
    Http::fake(['discord.com/*' => function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Http::response(null, 204);
    }]);

    app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, ChannelMode::Instant, null, null));
    $send->execute($user->fresh(), premiereEvent('Arrival', 'tmdb:2'));

    expect($levels)->toBe([$level, $level]);
});

test('a batch of releases follows a switch to instant even when its owner loaded the old mode', function () {
    Queue::fake([DeliverChannelMessage::class]);
    $user = User::factory()->create();
    $channel = discordChannel($user);
    $user->load('notificationChannels');

    $send = app(SendMediaNotification::class);
    $send->execute($user, premiereEvent());
    Queue::assertNothingPushed();
    app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, ChannelMode::Instant, null, null));
    Queue::assertPushed(DeliverChannelMessage::class, 1);

    $queries = queriesRunBy(function () use ($user, $send) {
        foreach (range(2, 6) as $number) {
            $send->execute($user, premiereEvent("Film {$number}", "tmdb:{$number}"));
        }
    });

    Queue::assertPushed(DeliverChannelMessage::class, 6);
    $reads = collect($queries)->filter(fn (QueryExecuted $query) => str_contains($query->sql, '"notification_channels"'));
    expect($reads->count())->toBeLessThanOrEqual(5);
});

test('an old job without an inbox id never sends a message', function () {
    Http::fake();
    $job = (new ReflectionClass(DeliverChannelMessage::class))->newInstanceWithoutConstructor();
    $job->__unserialize([]);
    app()->call([$job, 'handle']);

    Http::assertNothingSent();
});

test('a switch on the final instant attempt leaves only temporarily refused entries for the digest', function (int $status, bool $retry) {
    instanceTimezone('UTC');
    Queue::fake([DeliverChannelMessage::class]);
    $this->travelTo('2026-07-22 07:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user, ChannelMode::Instant);
    $send = app(SendMediaNotification::class);
    $send->execute($user, premiereEvent());
    $send->execute($user, premiereEvent('Arrival', 'tmdb:2'));

    Http::fake(['discord.com/*' => function (Request $request) use ($channel, $status) {
        if (isset($request['embeds']) && str_contains($request['embeds'][0]['title'], 'Arrival')) {
            app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, ChannelMode::Digest, null, null));

            return Http::response(null, $status);
        }

        return Http::response(null, 204);
    }]);

    foreach (Queue::pushed(DeliverChannelMessage::class) as $job) {
        $attempt = new FakeJob;
        $attempt->attempts = $job->tries;
        $job->setJob($attempt);
        app()->call([$job, 'handle']);
        $job->assertNotReleased();
    }

    $this->travelTo('2026-07-22 08:00:00');
    runChannelDigests();
    runChannelDigests();

    $digests = Http::recorded(fn (Request $request) => isset($request['content']));
    expect($digests)->toHaveCount($retry ? 1 : 0);
    if ($retry) {
        expect($digests->sole()[0]['content'])->toContain('[Arrival]')->not->toContain('[Dune]');
    }
})->with([[429, true], [503, true], [204, false], [404, false]]);
