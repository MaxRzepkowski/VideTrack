<?php

use App\Actions\Library\MarkWatched;
use App\Enums\TaskRunStatus;
use App\Integrations\Connections\ConnectionStatus;
use App\Integrations\Connections\OwnServerClient;
use App\Integrations\Connections\OwnServerUnavailable;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Tracearr\TracearrSource;
use App\Jobs\RunImport;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\ServiceConnection;
use App\Models\TaskRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;

/*
 * Tracearr is exercised on shapes taken from its own source (fixtures in
 * tests/Fixtures/transfer/tracearr, see the README there) — never live.
 */

beforeEach(function () {
    Sleep::fake();
});

const TRACEARR_ME = '7d9c1b8e-0000-4000-8000-000000000001';

function tracearrConnection(User $user, array $attributes = []): ServiceConnection
{
    return activeConnection($user, 'tracearr', ['url' => 'http://tracearr.lan:3000', 'key' => 'trr_pub_secret'], [
        'settings' => ['user_id' => TRACEARR_ME],
        ...$attributes,
    ]);
}

/**
 * The Matrix (603) and Game of Thrones (1399) with season 1's first two
 * episodes, stored locally.
 *
 * @return array{matrix: MediaItem, got: MediaItem}
 */
function tracearrCatalog(): array
{
    $show = showWithRefs('1399', [1 => ['2011-04-17', '2011-04-24']]);

    return ['matrix' => MediaItem::factory()->movie()->create(['provider_ref' => '603']), 'got' => $show];
}

/**
 * Two history pages joined by a cursor, and the show behind both episodes.
 *
 * @return array<string, mixed>
 */
function tracearrHistoryFakes(): array
{
    return [
        'tracearr.lan:3000/api/v2/public/history*' => fn (Request $request) => isset($request['cursor'])
            ? Http::response(jsonFixture('transfer/tracearr/history-2'))
            : Http::response(jsonFixture('transfer/tracearr/history-1')),
        'tracearr.lan:3000/api/v2/public/media/*' => Http::response(jsonFixture('transfer/tracearr/media-show')),
        ...providerDictionaryFakes(),
    ];
}

test('the integrations page offers Tracearr with an address and key form', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('settings.integrations.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.accounts', fn ($sources) => collect($sources)->contains(fn ($source) => $source['code'] === 'tracearr'
                && $source['connect']['method'] === 'form'
                && array_column($source['connect']['fields'], 'key') === ['url', 'key'])));
});

test('a key without the Tracearr prefix is turned down without asking Tracearr', function () {
    Http::fake();

    $this->actingAs(User::factory()->create())
        ->postJson('/settings/connections/tracearr/verify', ['values' => ['url' => 'http://tracearr.lan:3000', 'key' => 'abc123']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['connection' => 'A Tracearr API key starts with trr_pub_.']);

    Http::assertNothingSent();
});

test('an address that is not http is turned down', function () {
    Http::fake();

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.connections.verify', ['service' => 'tracearr']), ['values' => ['url' => 'file:///etc/passwd', 'key' => 'trr_pub_x']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['values.url' => 'Enter a web address starting with http:// or https://.']);

    Http::assertNothingSent();
});

test('a rejected key is asked about once', function (int $status, string $message) {
    Http::fake(['tracearr.lan:3000/*' => Http::response(['message' => 'nope'], $status)]);

    $this->actingAs(User::factory()->create())
        ->postJson('/settings/connections/tracearr/verify', ['values' => ['url' => 'http://tracearr.lan:3000', 'key' => 'trr_pub_bad']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['connection' => $message]);

    expect(requestsTo('/users'))->toBe(1);
})->with([
    'wrong key' => [401, 'Tracearr did not accept this API key.'],
    'not the owner' => [403, 'This API key does not belong to the Tracearr owner account.'],
    'not Tracearr' => [404, 'There is no Tracearr API at this address.'],
]);

test('a good key lists the people Tracearr watches', function () {
    Http::fake(['tracearr.lan:3000/api/v2/public/users*' => Http::response(jsonFixture('transfer/tracearr/users'))]);

    $this->actingAs(User::factory()->create())
        ->postJson('/settings/connections/tracearr/verify', ['values' => ['url' => 'http://tracearr.lan:3000/', 'key' => 'trr_pub_secret']])
        ->assertOk()
        ->assertJsonPath('choices.0', ['id' => TRACEARR_ME, 'label' => 'alex'])
        ->assertJsonPath('choices.1.label', 'guest');

    Http::assertSent(fn (Request $request) => $request->url() === 'http://tracearr.lan:3000/api/v2/public/users?pageSize=100'
        && $request->header('Authorization') === ['Bearer trr_pub_secret']);
});

test('connecting keeps the base address, the key and the picked person', function () {
    Http::fake(['tracearr.lan:3000/api/v2/public/users*' => Http::response(jsonFixture('transfer/tracearr/users'))]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/settings/connections/tracearr', [
            'values' => ['url' => 'http://tracearr.lan:3000/api/v2/public/', 'key' => 'trr_pub_secret'],
            'choice' => TRACEARR_ME,
        ])
        ->assertOk()
        ->assertJsonPath('connection.account', 'alex');

    $connection = $user->serviceConnections()->sole();

    expect($connection->credential('url'))->toBe('http://tracearr.lan:3000')
        ->and($connection->credential('key'))->toBe('trr_pub_secret')
        ->and($connection->setting('user_id'))->toBe(TRACEARR_ME);
});

test('a run reads the finished films and episodes of that one person', function () {
    Http::fake(tracearrHistoryFakes());
    ['matrix' => $matrix] = tracearrCatalog();
    $user = User::factory()->create();
    $connection = tracearrConnection($user);

    $taskRun = runConnectionImport($connection, 'tracearr');

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($user->plays()->where('media_item_id', $matrix->id)->sole()->watched_at->toIso8601String())->toBe('2026-09-20T21:16:00+00:00');

    $episodes = $user->plays()->whereHas('mediaItem', fn ($q) => $q->where('type', 'episode'))
        ->with('mediaItem')->orderBy('watched_at')->get();

    expect($episodes->map(fn ($play) => $play->mediaItem->provider_ref)->all())->toBe(['1399:1:1', '1399:1:2'])
        ->and($taskRun->errors)->toContain('Home Video (2019): Tracearr knows no TMDB, IMDb or TVDB id for it.');

    // Only this person, only finished viewings; the first run has no since.
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/history')
        && $request['user_id'] === TRACEARR_ME
        && $request['watched'] === 'true'
        && ! isset($request['since']));

    // One lookup for the show behind both episodes.
    expect(requestsTo('/media/'))->toBe(1)
        ->and(requestsTo('/history'))->toBe(2)
        ->and($connection->refresh()->state)->toBe(['since' => now()->subDay()->toIso8601ZuluString()]);
});

test('the next run starts from the saved position', function () {
    Http::fake(tracearrHistoryFakes());
    tracearrCatalog();
    $connection = tracearrConnection(User::factory()->create(), ['state' => ['since' => '2026-09-19T08:00:00Z']]);

    runConnectionImport($connection, 'tracearr');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/history')
        && $request['since'] === '2026-09-19T08:00:00Z');
});

test('a viewing a webhook already logged is not logged again', function () {
    Http::fake(tracearrHistoryFakes());
    ['matrix' => $matrix] = tracearrCatalog();
    $user = User::factory()->create();

    // The media server's own webhook saw the same viewing end a few minutes apart.
    app(MarkWatched::class)->execute($user, $matrix, WatchedAt::at(CarbonImmutable::parse('2026-09-20T21:10:00Z')));

    runConnectionImport(tracearrConnection($user), 'tracearr');

    expect($user->plays()->where('media_item_id', $matrix->id)->count())->toBe(1);
});

test('the same run twice adds nothing', function () {
    Http::fake(tracearrHistoryFakes());
    tracearrCatalog();
    $user = User::factory()->create();
    $connection = tracearrConnection($user);

    runConnectionImport($connection, 'tracearr');
    $plays = $user->plays()->count();
    $connection->update(['state' => null]);
    runConnectionImport($connection, 'tracearr');

    expect($user->plays()->count())->toBe($plays)->and($plays)->toBe(3);
});

test('a revoked key expires the connection and is not retried', function () {
    Http::fake(['tracearr.lan:3000/*' => Http::response(['message' => 'Invalid API key'], 401)]);
    $user = User::factory()->create();
    $connection = tracearrConnection($user);

    $job = new RunImport(TaskRun::queueTask('import-tracearr', $user->id), 'tracearr', ImportInput::connection($connection), ImportSelection::everything());

    app()->call([$job, 'handle']);

    $run = TaskRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(TaskRunStatus::Failure)
        ->and($run->summary)->toContain('The server stopped accepting this API key.');

    expect($connection->refresh()->status)->toBe(ConnectionStatus::Expired)
        ->and(requestsTo('/history'))->toBe(1);
});

test('a cursor Tracearr sends twice ends the run instead of reading the same page forever', function () {
    Http::fake([
        'tracearr.lan:3000/api/v2/public/history*' => Http::response(jsonFixture('transfer/tracearr/history-1')),
        'tracearr.lan:3000/api/v2/public/media/*' => Http::response(jsonFixture('transfer/tracearr/media-show')),
        ...providerDictionaryFakes(),
    ]);
    tracearrCatalog();

    $taskRun = runConnectionImport(tracearrConnection(User::factory()->create()), TracearrSource::CODE);

    expect($taskRun->status)->toBe(TaskRunStatus::Failure)
        ->and($taskRun->summary)->toBe(__('import.service_sent_nothing_new', ['service' => app(TracearrSource::class)->label()]))
        ->and(requestsTo('/history'))->toBe(2);
});

test('a list of people that keeps pointing to the same page is said under the form', function () {
    $users = jsonFixture('transfer/tracearr/users');
    Http::fake(['tracearr.lan:3000/api/v2/public/users*' => Http::response([...$users, 'meta' => ['nextCursor' => 'again', 'pageSize' => 100]])]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.connections.verify', 'tracearr'), ['values' => ['url' => 'http://tracearr.lan:3000', 'key' => 'trr_pub_secret']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['connection' => __('import.service_sent_nothing_new', ['service' => 'Tracearr'])]);

    expect(requestsTo('/users'))->toBe(2);
});

test('a transient Tracearr failure is retried', function () {
    $answers = [Http::response([], 503), Http::response(['data' => [], 'meta' => ['nextCursor' => null, 'pageSize' => 100]])];
    Http::fake(['tracearr.lan:3000/*' => function () use (&$answers) {
        return array_shift($answers);
    }]);

    expect(runConnectionImport(tracearrConnection(User::factory()->create()), 'tracearr')->status)->toBe(TaskRunStatus::Success)
        ->and(requestsTo('/history'))->toBe(2);

    Sleep::assertSleptTimes(1);
});

test('a busy Tracearr leaves a fresh run, a minute later when it names no wait', function () {
    Http::fake(['tracearr.lan:3000/*' => Http::response([], 429)]);
    $user = User::factory()->create();

    expect(postponedBy($user, TracearrSource::CODE, ImportInput::connection(tracearrConnection($user))))->toBe(OwnServerClient::DEFAULT_WAIT_SECONDS);
    Http::assertSentCount(1);
});

test('an ordinary account cannot point the server at itself', function (string $address) {
    Http::fake();

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.connections.verify', ['service' => 'tracearr']), ['values' => ['url' => $address, 'key' => 'trr_pub_secret']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['values.url' => __('common.this_address_leads_to_the_server')]);

    Http::assertNothingSent();
})->with([
    'its loopback' => 'http://localhost:3000',
    'a container beside it' => 'http://tracearr:3000',
    'a cloud metadata endpoint' => 'http://169.254.169.254',
    'IPv6 loopback' => 'http://[::1]:3000',
    'a name with one address of the server among public ones' => 'http://rebound.example.com',
]);

test('every account may connect a Tracearr in the home network', function () {
    Http::fake(['tracearr.lan:3000/*' => Http::response(['data' => [['id' => TRACEARR_ME, 'username' => 'alex']], 'meta' => []])]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.connections.verify', ['service' => 'tracearr']), ['values' => ['url' => 'http://tracearr.lan:3000', 'key' => 'trr_pub_secret']])
        ->assertOk();
});

test('a Tracearr beside the server takes an administrator, or its host listed by the operator', function () {
    Http::fake(['tracearr:3000/*' => Http::response(['data' => [['id' => TRACEARR_ME, 'username' => 'alex']], 'meta' => []])]);
    $verify = fn (User $user) => $this->actingAs($user)
        ->postJson(route('settings.connections.verify', ['service' => 'tracearr']), ['values' => ['url' => 'http://tracearr:3000', 'key' => 'trr_pub_secret']]);

    $verify(User::factory()->admin()->create())->assertOk();

    config(['tracker.integrations.private_hosts' => 'tracearr']);
    $verify(User::factory()->create())->assertOk();
});

test('a public address is open to every account, and a redirect it answers with is not followed', function () {
    Http::fake([
        'tracearr.example.com/*' => Http::response(null, 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        '169.254.169.254/*' => Http::response(['data' => []]),
    ]);

    $this->actingAs(User::factory()->create())
        ->postJson(route('settings.connections.verify', ['service' => 'tracearr']), ['values' => ['url' => 'https://tracearr.example.com', 'key' => 'trr_pub_secret']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['connection' => __('import.service_could_not_be_read_at', ['service' => 'Tracearr'])]);

    Http::assertSentCount(1);
});

test('a server out of reach or failing is an outage while connecting, not a refusal', function (?int $status, string $message) {
    Http::fake(['tracearr.lan:3000/*' => $status === null ? Http::failedConnection() : Http::response('', $status)]);
    $server = app(OwnServerClient::class);
    $request = $server->to($server->pinTyped('http://tracearr.lan:3000', '/api', User::factory()->create()), '');

    expect(fn () => $server->check($request, 'Tracearr', '/users'))
        ->toThrow(fn (OwnServerUnavailable $e) => expect($e->wording())->toBe($message));

    Http::assertSentCount(1);
})->with([
    'out of reach' => [null, 'Tracearr could not be reached at this address.'],
    'failing' => [503, 'Tracearr answered 503; try again later.'],
]);

test('a run checks the address again, so a host the operator stopped allowing is no longer read', function () {
    config(['tracker.integrations.private_hosts' => 'tracearr']);
    $connection = tracearrConnection(User::factory()->create(), [
        'credentials' => ['url' => 'http://tracearr:3000', 'key' => 'trr_pub_secret'],
    ]);
    config(['tracker.integrations.private_hosts' => '']);
    Http::fake();

    runConnectionImport($connection, 'tracearr');

    Http::assertNothingSent();
    // Only connecting again with an allowed address fixes it.
    expect($connection->refresh()->status)->toBe(ConnectionStatus::Expired);
});

test('a run whose address resolves to nothing this time is tried again, not given up', function () {
    $connection = tracearrConnection(User::factory()->create(), [
        'credentials' => ['url' => 'http://gone.lan:3000', 'key' => 'trr_pub_secret'],
    ]);
    Http::fake();

    expect(fn () => runConnectionImport($connection, 'tracearr'))->toThrow(OwnServerUnavailable::class);
    expect($connection->refresh()->status)->toBe(ConnectionStatus::Active);
});

test('a viewing Tracearr sends without its title is still told apart in the report', function (array $viewing, string $label) {
    Http::fake([
        ...tracearrHistoryFakes(),
        'tracearr.lan:3000/api/v2/public/history*' => Http::response(['data' => [[
            'id' => 'c0000000-0000-4000-8000-000000000009', 'stopped_at' => '2026-09-23T18:30:00.000Z', 'watched' => true, ...$viewing,
        ]], 'meta' => ['nextCursor' => null, 'pageSize' => 100]]),
    ]);

    $taskRun = runConnectionImport(tracearrConnection(User::factory()->create(['locale' => 'pl'])), 'tracearr');

    expect(implode("\n", $taskRun->errors))->toContain($label);
})->with([
    'a film' => [['media_type' => 'movie', 'year' => 2019], 'Pozycja bez tytułu (2019)'],
    'an episode' => [['media_type' => 'episode', 'season_number' => 1, 'episode_number' => 2], 'Pozycja bez tytułu S01E02'],
]);
