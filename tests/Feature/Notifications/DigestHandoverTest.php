<?php

use App\Actions\Media\SendMediaNotification;
use App\Actions\Users\UpdateChannel;
use App\Models\User;
use App\Notifications\Channels\ChannelMode;
use App\Notifications\Channels\DailyDigests;
use App\Notifications\Channels\Data\ChannelSettings;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

test('a queue failure during a switch resumes just the unsent part on the same instant channel', function (string $change) {
    config(['queue.default' => 'database']);
    // The entries are 47 hours old at the first attempt, 49 at recovery.
    $this->travelTo('2026-07-20 09:00:00');
    $user = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $channel = discordChannel($user);
    $send = app(SendMediaNotification::class);
    foreach (range(1, 25) as $number) {
        $send->execute($user, premiereEvent(str_repeat('A', 100)." {$number}", "tmdb:{$number}"));
    }

    $delivered = 0;
    Http::fake(['discord.com/*' => function (Request $request) use ($channel, &$delivered) {
        $delivered = substr_count($request['content'], '•');
        app(UpdateChannel::class)->execute($channel, null, new ChannelSettings(null, ChannelMode::Instant, null, null));

        return Http::response(null, 204);
    }]);

    Exceptions::fake();
    $jobs = DB::table('jobs')->count();
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        if (str_starts_with($query->sql, 'insert into "jobs"') && in_array(++$inserts, [2, 4], true)) {
            throw new RuntimeException('Queue interrupted.');
        }
    });

    $this->travelTo('2026-07-22 08:00:00');
    expect(app(DailyDigests::class)->send()->failed)->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $error) => $error->getMessage() === 'Queue interrupted.');
    expect($delivered)->toBeGreaterThan(0)->toBeLessThan(23);
    $this->assertDatabaseCount('jobs', $jobs);

    $this->travelTo('2026-07-22 09:00:00');
    expect(app(DailyDigests::class)->send()->failed)->toBe(1);
    $this->assertDatabaseCount('jobs', $jobs);

    if ($change === 'same') {
        // This newer entry already has its own job and was never in the digest.
        $send->execute($user, premiereEvent('Later', 'tmdb:42'));
        $jobs++;
    } elseif ($change === 'owner') {
        $other = User::factory()->create();
        $send->execute($other, premiereEvent('Arrival', 'tmdb:99'));
        $channel->update(['user_id' => $other->id]);
    } elseif ($change === 'replacement') {
        $channel->delete();
        discordChannel($user, ChannelMode::Instant);
    }

    $this->travelTo('2026-07-22 10:00:00');
    expect(app(DailyDigests::class)->send()->failed)->toBe(0);
    app(DailyDigests::class)->send();
    Http::assertSentCount(1);
    $this->assertDatabaseCount('jobs', $jobs + ($change === 'same' ? 25 - $delivered : 0));
})->with(['same', 'owner', 'replacement']);

test('a digest run without failed handovers leaves the cache untouched', function () {
    Event::fake([KeyWritten::class, KeyForgotten::class]);

    app(DailyDigests::class)->send();

    Event::assertNotDispatched(KeyWritten::class);
    Event::assertNotDispatched(KeyForgotten::class);
});
