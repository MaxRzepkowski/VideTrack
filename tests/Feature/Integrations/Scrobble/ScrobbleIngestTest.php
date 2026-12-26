<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Scrobble\ApplyScrobbleEvent;
use App\Actions\Scrobble\SettleDelivery;
use App\Catalog\MediaKind;
use App\Catalog\ProviderKeyRejected;
use App\Enums\PlayOutcome;
use App\Enums\WebhookDeliveryStatus;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Jobs\ProcessScrobbleEvent;
use App\Library\Events\PlayRecorded;
use App\Library\PlaybackCompletion;
use App\Library\ScrobbleDedup;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\Rating;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\ExternalServiceException;
use App\Tasks\Maintenance\Checks\ExpiredDataCleanup;
use App\Tasks\Maintenance\MaintenanceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fake source's payload is already a normalized event, so these
 * exercise the framework itself: routing, logging, deduplication, the
 * threshold, and the actions the pipeline ends in.
 */
function postScrobble(WebhookEndpoint $endpoint, array $payload): TestResponse
{
    return test()->postJson("/webhooks/{$endpoint->source}/{$endpoint->token}", $payload);
}

function completedMovie(array $payload = []): array
{
    Http::fake(['*/movie/603*' => Http::response(jsonFixture('tmdb/movie'))]);

    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    return [$user, $endpoint, [
        'kind' => 'complete',
        'media_kind' => 'movie',
        'ids' => ['tmdb' => '603'],
        'title' => 'The Matrix',
        'year' => 1999,
        ...$payload,
    ]];
}

test('a completed movie becomes a play, announced as a scrobble', function () {
    Http::fake(providerDictionaryFakes());

    Event::fake([PlayRecorded::class]);

    [$user, $endpoint, $payload] = completedMovie();

    postScrobble($endpoint, $payload)->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::where('user_id', $user->id)->count())->toBe(1);

    Event::assertDispatched(PlayRecorded::class, fn (PlayRecorded $e): bool => $e->source->value() === 'scrobble:fake');

    $delivery = WebhookDelivery::query()->firstOrFail();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Accepted)
        ->and($delivery->kind)->toBe('complete')
        ->and($delivery->media_label)->toBe('The Matrix (1999)')
        ->and($endpoint->refresh()->last_received_at)->not->toBeNull();
});

test('a stop past the threshold counts as watched, below it does not', function () {
    Http::fake(providerDictionaryFakes());

    [$user, $endpoint, $payload] = completedMovie(['kind' => 'stop', 'percent' => 92]);

    postScrobble($endpoint, $payload)->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::where('user_id', $user->id)->count())->toBe(1);

    postScrobble($endpoint, [...$payload, 'percent' => 40, 'title' => 'Half-watched'])
        ->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::where('user_id', $user->id)->count())->toBe(1)
        ->and(WebhookDelivery::query()->latest('id')->firstOrFail()->message)->toBe('below_threshold');
});

test('a stop in a title\'s closing minutes counts short of the threshold, once past its floor, by the length the sender gives', function () {
    Http::fake(providerDictionaryFakes());

    // A short film: the credits are a fifth of it.
    $length = 24 * 60;
    $minutes = config()->integer('tracker.scrobble.credits_minutes');
    $inCredits = 100 - ($minutes - 1) * 60 * 100 / $length;
    [$user, $endpoint, $payload] = completedMovie(['kind' => 'stop', 'length_seconds' => $length]);

    postScrobble($endpoint, [...$payload, 'percent' => config()->integer('tracker.scrobble.credits_floor') - 1, 'title' => 'Stopped early'])
        ->assertStatus(Response::HTTP_ACCEPTED);
    postScrobble($endpoint, [...$payload, 'percent' => 100 - ($minutes + 1) * 60 * 100 / $length, 'title' => 'Stopped before the credits'])
        ->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::where('user_id', $user->id)->count())->toBe(0);

    postScrobble($endpoint, [...$payload, 'percent' => $inCredits])->assertStatus(Response::HTTP_ACCEPTED);

    expect($inCredits)->toBeLessThan((float) PlaybackCompletion::threshold())
        ->and(Play::where('user_id', $user->id)->count())->toBe(1);
});

test('a sender that gives no length is weighed by the runtime the catalog has for a film or an episode, not for a type counting its own progress', function () {
    enableBooksModule();
    $minutes = config()->integer('tracker.scrobble.credits_minutes');
    $percent = 100 - ($minutes - 1) * 100 / 24;
    $film = MediaItem::factory()->movie()->create(['runtime' => 24]);
    $book = MediaItem::factory()->book()->create(['runtime' => 24]);
    $user = User::factory()->create();
    $stop = new ScrobbleEvent(ScrobbleEventKind::Stop, MediaKind::Movie, [], progressPercent: $percent);

    app(ApplyScrobbleEvent::class)->execute($user, $film, $stop);
    app(ApplyScrobbleEvent::class)->execute($user, $book, new ScrobbleEvent(ScrobbleEventKind::Stop, MediaKind::Book, [], progressPercent: $percent));

    expect($percent)->toBeLessThan((float) PlaybackCompletion::threshold())
        ->and($user->plays()->where('media_item_id', $film->id)->count())->toBe(1)
        ->and($user->plays()->where('media_item_id', $book->id)->count())->toBe(0);
});

test('the same viewing reported by a second endpoint is not logged twice', function () {
    Http::fake(providerDictionaryFakes());

    [$user, $endpoint, $payload] = completedMovie(['occurred_at' => '2026-07-01 21:00:00']);
    $other = fakeScrobbleEndpoint($user, ['label' => 'Second server']);

    postScrobble($endpoint, $payload)->assertStatus(Response::HTTP_ACCEPTED);
    postScrobble($other, $payload)->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::where('user_id', $user->id)->count())->toBe(1)
        ->and(WebhookDelivery::query()->latest('id')->firstOrFail()->message)->toBe('already_played');
});

test('a viewing reported in UTC lands on the instance\'s clock and is weighed against plays on it', function () {
    instanceTimezone('Europe/Warsaw');
    Http::fake(providerDictionaryFakes());

    [$user, $endpoint, $payload] = completedMovie();
    $movie = MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-07-01 21:00:00')));

    // Half an hour past the window on the instance's clock, but inside it
    // if the report's UTC hour were taken for the instance's own.
    $reported = CarbonImmutable::parse('2026-07-01 21:00:00')->addHours(ScrobbleDedup::windowHours())->addMinutes(30);

    postScrobble($endpoint, [...$payload, 'occurred_at' => $reported->utc()->toIso8601ZuluString()])->assertStatus(Response::HTTP_ACCEPTED);

    expect(DB::table('plays')->where('user_id', $user->id)->orderBy('id')->pluck('watched_at')->all())
        ->toBe(['2026-07-01 21:00:00', $reported->toDateTimeString()]);
});

test('an identical retransmission to the same endpoint is one delivery', function () {
    Http::fake(providerDictionaryFakes());

    [$user, $endpoint, $payload] = completedMovie();

    postScrobble($endpoint, $payload)->assertStatus(Response::HTTP_ACCEPTED);
    postScrobble($endpoint, $payload)->assertNoContent();

    expect(WebhookDelivery::query()->latest('id')->firstOrFail()->message)->toBe('duplicate_delivery')
        ->and(Play::where('user_id', $user->id)->count())->toBe(1);
});

test('a partial stop on a book records the page it reached', function () {
    enableBooksModule();
    // The ISBN lands on the book; persisting it then reads its details.
    fakeHardcover(['ByIsbn' => 'by_isbn', 'Details' => 'book']);

    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    postScrobble($endpoint, [
        'kind' => 'stop',
        'media_kind' => 'book',
        'ids' => ['isbn' => '9780261103344'],
        'percent' => 50,
        'title' => 'The Hobbit',
    ]);

    // 320 pages in the fixture, so halfway is page 160.
    expect(MediaUserState::where('user_id', $user->id)->value('progress'))->toBe(160)
        ->and(WebhookDelivery::query()->firstOrFail()->status)->toBe(WebhookDeliveryStatus::Accepted);
});

test('a rating event sets the rating', function () {
    Http::fake(providerDictionaryFakes());

    [$user, $endpoint, $payload] = completedMovie(['kind' => 'rate', 'rating' => 9]);

    postScrobble($endpoint, $payload)->assertStatus(Response::HTTP_ACCEPTED);

    expect(Rating::where('user_id', $user->id)->value('rating'))->toBe(9)
        ->and(Play::where('user_id', $user->id)->count())->toBe(0);
});

test('an episode resolves through its show and season numbers', function () {
    Http::fake([
        '*/tv/1399/season/1/episode/1*' => Http::response(jsonFixture('tmdb/episode')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => tmdbShowAnswer(seasons: [1 => jsonFixture('tmdb/season')]),
        ...providerDictionaryFakes(),
    ]);

    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    postScrobble($endpoint, [
        'kind' => 'complete',
        'media_kind' => 'episode',
        // The show's id, said to be the show's: the episode's own ids are a
        // different number entirely.
        'series_ids' => ['tmdb' => '1399'],
        'season' => 1,
        'episode' => 1,
        'title' => 'Winter Is Coming',
    ])->assertStatus(Response::HTTP_ACCEPTED);

    $play = Play::query()->with('mediaItem')->firstOrFail();

    expect($play->mediaItem->type)->toBe('episode')
        ->and($play->mediaItem->provider_ref)->toBe('1399:1:1')
        ->and($play->outcome)->toBe(PlayOutcome::Completed);
});

test('an episode stopped in its credits counts at its stop once the next one starts, and the log says so', function (array $order) {
    Http::fake([
        '*/tv/1399/season/1/episode/*' => Http::response(jsonFixture('tmdb/episode')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => tmdbShowAnswer(seasons: [1 => jsonFixture('tmdb/season')]),
        ...providerDictionaryFakes(),
    ]);

    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);
    $episode = fn (int $number, array $event) => ['media_kind' => 'episode', 'series_ids' => ['tmdb' => '1399'], 'season' => 1, 'episode' => $number, ...$event];
    $events = [
        'stop' => $episode(1, ['kind' => 'stop', 'percent' => config()->integer('tracker.scrobble.next_episode_floor') + 10, 'occurred_at' => '2026-10-10 20:00:00', 'title' => 'Stopped']),
        'start' => $episode(2, ['kind' => 'start', 'occurred_at' => '2026-10-10 20:01:00', 'title' => 'Started']),
    ];

    foreach ($order as $event) {
        postScrobble($endpoint, $events[$event])->assertStatus(Response::HTTP_ACCEPTED);
    }

    $play = $user->plays()->with('mediaItem')->sole();

    expect($play->mediaItem->provider_ref)->toBe('1399:1:1')
        ->and($play->watched_at->toDateTimeString())->toBe('2026-10-10 20:00:00')
        ->and(WebhookDelivery::query()->latest('id')->firstOrFail()->only('status', 'message'))->toBe([
            'status' => WebhookDeliveryStatus::Accepted,
            'message' => $order === ['stop', 'start'] ? 'previous_episode_counted' : 'counted_as_the_next_episode_started',
        ]);
})->with([
    'the stop first' => [['stop', 'start']],
    'the next one first' => [['start', 'stop']],
]);

test("an episode's own id places the episode, never a show that shares the number", function () {
    Http::fake([
        // tt1480055 is an episode of Game of Thrones; find/ says so by
        // answering in the episode bucket and nowhere else.
        '*/find/tt1480055*' => Http::response([
            'movie_results' => [],
            'tv_results' => [],
            'tv_episode_results' => [[
                'id' => 63056,
                'show_id' => 1399,
                'season_number' => 1,
                'episode_number' => 1,
            ]],
        ]),
        '*/tv/1399/season/1/episode/1*' => Http::response(jsonFixture('tmdb/episode')),
        '*/tv/1399/season/1*' => Http::response(jsonFixture('tmdb/season')),
        '*/tv/1399*' => tmdbShowAnswer(seasons: [1 => jsonFixture('tmdb/season')]),
        ...providerDictionaryFakes(),
    ]);

    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    postScrobble($endpoint, [
        'kind' => 'complete',
        'media_kind' => 'episode',
        'ids' => ['imdb' => 'tt1480055'],
        'season' => 1,
        'episode' => 1,
        'title' => 'Winter Is Coming',
    ])->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::query()->with('mediaItem')->firstOrFail()->mediaItem->provider_ref)->toBe('1399:1:1');
});

test("an episode's bare tmdb number is never read as a show", function () {
    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    // 63056 is the TMDB id of an episode. Read as a show it would be a
    // different series altogether, so it resolves to nothing at all.
    postScrobble($endpoint, [
        'kind' => 'complete',
        'media_kind' => 'episode',
        'ids' => ['tmdb' => '63056'],
        'season' => 1,
        'episode' => 1,
    ])->assertStatus(Response::HTTP_ACCEPTED);

    expect(Play::count())->toBe(0)
        ->and(WebhookDelivery::query()->firstOrFail()->status)->toBe(WebhookDeliveryStatus::Unmatched);
});

test('an id nobody can place is logged as unmatched', function () {
    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    postScrobble($endpoint, [
        'kind' => 'complete',
        'media_kind' => 'movie',
        'ids' => ['nonsense' => 'xyz'],
        'title' => 'Who knows',
    ])->assertStatus(Response::HTTP_ACCEPTED);

    $delivery = WebhookDelivery::query()->firstOrFail();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Unmatched)
        ->and($delivery->message)->toBe('no_external_id_match')
        ->and(Play::count())->toBe(0);
});

test('a payload that is not an event is answered quietly', function () {
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());

    postScrobble($endpoint, ['kind' => 'noise'])->assertNoContent();

    expect(WebhookDelivery::query()->firstOrFail()->message)->toBe('not_an_event');
});

test('a broken payload is logged and still answered 204, never 5xx', function () {
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());

    postScrobble($endpoint, ['kind' => 'broken'])->assertNoContent();

    expect(WebhookDelivery::query()->firstOrFail()->status)->toBe(WebhookDeliveryStatus::Error);
});

test('an oversized payload is dropped without a crash', function () {
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());

    postScrobble($endpoint, [
        'kind' => 'complete',
        'media_kind' => 'movie',
        'ids' => ['tmdb' => '603'],
        'padding' => str_repeat('x', 300 * 1024),
    ])->assertNoContent();

    expect(WebhookDelivery::query()->firstOrFail()->message)->toBe('payload_too_large');
});

test('a wrong token, a wrong source and a disabled endpoint are all 404', function () {
    $user = User::factory()->create();
    $endpoint = fakeScrobbleEndpoint($user);

    $this->postJson("/webhooks/fake/{$endpoint->token}x", ['kind' => 'noise'])->assertNotFound();
    $this->postJson("/webhooks/plex/{$endpoint->token}", ['kind' => 'noise'])->assertNotFound();

    $endpoint->update(['enabled' => false]);

    postScrobble($endpoint, ['kind' => 'noise'])->assertNotFound();
});

test('a blocked account stops receiving scrobbles', function () {
    $user = User::factory()->create(['blocked_at' => now()]);
    $endpoint = fakeScrobbleEndpoint($user);

    postScrobble($endpoint, ['kind' => 'noise'])->assertNotFound();
});

test('the ingest route carries no session and needs no csrf token', function () {
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());

    $response = postScrobble($endpoint, ['kind' => 'noise']);

    $response->assertNoContent();

    // No session cookie means no session was started: the route never
    // entered the web middleware group.
    expect($response->headers->getCookies())->toBe([]);
});

test('the ingest route is throttled per token', function () {
    config(['tracker.rate_limits.webhooks_per_endpoint' => 1]);
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());
    $another = fakeScrobbleEndpoint(User::factory()->create());

    postScrobble($endpoint, ['kind' => 'noise'])->assertNoContent();
    postScrobble($endpoint, ['kind' => 'noise'])->assertStatus(429);
    postScrobble($another, ['kind' => 'noise'])->assertNoContent();
});

test('deliveries are pruned by age and by count', function () {
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());

    WebhookDelivery::query()->create([
        'webhook_endpoint_id' => $endpoint->id,
        'status' => WebhookDeliveryStatus::Accepted,
        'created_at' => CarbonImmutable::now()->subDays(60),
        'updated_at' => CarbonImmutable::now()->subDays(60),
    ]);

    $kept = config()->integer('tracker.retention.webhook_deliveries_per_endpoint');

    foreach (range(1, $kept + 5) as $ignored) {
        WebhookDelivery::query()->create([
            'webhook_endpoint_id' => $endpoint->id,
            'status' => WebhookDeliveryStatus::Accepted,
        ]);
    }

    app(MaintenanceChecks::class)->perform('run-of-alex', [ExpiredDataCleanup::CODE]);

    expect(WebhookDelivery::query()->count())->toBe($kept);
});

test('an endpoint mints its own token', function () {
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());

    expect($endpoint->token)->toHaveLength(48)
        ->and($endpoint->toArray())->not->toHaveKey('token');
});

test('url tokens are stored encrypted and found by their hash', function () {
    $user = User::factory()->create();
    $endpoint = scrobbleEndpoint($user, 'fake');
    $calendar = $user->calendarToken();

    $endpointRow = DB::table('webhook_endpoints')->where('id', $endpoint->id)->first();
    $userRow = DB::table('users')->where('id', $user->id)->first();

    expect($endpointRow->token)->not->toBe($endpoint->token)
        ->and($endpointRow->token_hash)->toBe(hash('sha256', $endpoint->token))
        ->and($userRow->calendar_token)->not->toBe($calendar)
        ->and($userRow->calendar_token_hash)->toBe(hash('sha256', $calendar))
        // The settings page still shows the address it can rebuild.
        ->and($endpoint->fresh()->token)->toBe($endpoint->token);

    $this->get("/calendar/{$calendar}.ics")->assertOk();
});

test('a delivery read as an event or as routine traffic keeps no payload, one naming no event keeps it', function () {
    Http::fake(providerDictionaryFakes());
    [, $endpoint, $payload] = completedMovie();

    postScrobble($endpoint, [...$payload, 'account' => 'Grandma'])->assertStatus(Response::HTTP_ACCEPTED);
    postScrobble($endpoint, ['kind' => 'noise', 'account' => 'Grandma'])->assertNoContent();
    postScrobble($endpoint, ['something' => 'else'])->assertNoContent();

    $deliveries = WebhookDelivery::query()->orderBy('id')->get();

    expect($deliveries[0]->payload)->toBeNull()
        ->and($deliveries[1]->message)->toBe('not_an_event')
        ->and($deliveries[1]->payload)->toBeNull()
        ->and($deliveries[2]->message)->toBe('not_an_event')
        ->and($deliveries[2]->payload)->toBe(['something' => 'else']);
});

test('when a server was last heard from is written once a minute, not on every request', function () {
    [, $endpoint] = completedMovie();

    postScrobble($endpoint, ['not' => 'an event']);
    $first = $endpoint->refresh()->last_received_at;

    $this->travel(30)->seconds();
    postScrobble($endpoint, ['not' => 'an event']);
    expect($endpoint->refresh()->last_received_at?->equalTo($first))->toBeTrue();

    $this->travel(31)->seconds();
    postScrobble($endpoint, ['not' => 'an event']);
    expect($endpoint->refresh()->last_received_at?->gt($first))->toBeTrue();
});

test('a delivery that could not be saved says so on the card, without the exception', function () {
    Http::fake(['*' => Http::response(null, 500)]);
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());
    $delivery = $endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Received]);
    $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, ['tmdb' => '603']);

    $job = new ProcessScrobbleEvent($delivery->id, $event);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(ExternalServiceException::class);

    expect($endpoint->refresh()->last_error)->toBe(SettleDelivery::SAVE_FAILED)
        ->and($delivery->refresh()->message)->toBe('processing_failed');
});

test('a foreign id that could not be looked up is retried, not settled as unmatched', function () {
    Http::fake(['*' => Http::response(null, 503)]);
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());
    $delivery = $endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Received]);
    $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Episode, ['tvdb' => '349232']);

    $job = new ProcessScrobbleEvent($delivery->id, $event);

    // A media server never sends the event twice: an outage must reach the
    // worker, which tries again later.
    expect(fn () => app()->call([$job, 'handle']))->toThrow(ExternalServiceException::class);

    expect($delivery->refresh()->status)->not->toBe(WebhookDeliveryStatus::Unmatched);
});

test('a title its provider no longer knows is logged as unmatched, without a retry or a failure on the card', function () {
    Http::fake(['*' => Http::response(['status_code' => 34], 404)]);
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());
    $delivery = $endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Received]);

    app()->call([new ProcessScrobbleEvent($delivery->id, new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, ['tmdb' => '603'])), 'handle']);

    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Unmatched)
        ->and($delivery->message)->toBe('no_external_id_match')
        ->and($endpoint->refresh()->last_error)->toBeNull();
});

test('a lookup the provider refuses is logged as failed once, without a retry, and reported', function () {
    Exceptions::fake();
    Http::fake(['*' => Http::response(['status_code' => 7], 401)]);
    $endpoint = fakeScrobbleEndpoint(User::factory()->create());
    $delivery = $endpoint->deliveries()->create(['status' => WebhookDeliveryStatus::Received]);

    app()->call([new ProcessScrobbleEvent($delivery->id, new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, ['tmdb' => '603'])), 'handle']);

    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Error)
        ->and($endpoint->refresh()->last_error)->toBe(SettleDelivery::SAVE_FAILED);

    Exceptions::assertReported(ProviderKeyRejected::class);
});
