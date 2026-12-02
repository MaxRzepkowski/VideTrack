<?php

use App\Models\MaintenanceCheckState;
use App\Models\User;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\MaintenanceChecks;
use App\Tasks\Maintenance\MaintenanceRegistry;
use App\Tasks\Updates\AvailableUpdate;
use App\Tasks\Updates\GitHubReleasesClient;
use App\Tasks\Updates\NewVersion;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Sleep::fake();
    config([
        'tracker.version' => '0.6.0',
        'tracker.source_url' => 'https://github.com/example/videtrack',
        'tracker.check_for_updates' => true,
    ]);
});

/** The nightly check run with GitHub answering `$answer` to whatever it is asked. */
function checkForUpdates(mixed $answer, int $status = 200): void
{
    Http::fake(['api.github.com/*' => Http::response($answer, $status)]);

    app(MaintenanceChecks::class)->perform('run-1', [NewVersion::CODE]);
}

test('a newer release on GitHub is said on the overview and on About, linked to its page', function () {
    checkForUpdates(['tag_name' => 'v0.7.0', 'html_url' => 'https://github.com/example/videtrack/releases/tag/v0.7.0']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/example/videtrack/releases/latest'
        && $request->method() === 'GET'
        && $request->header('User-Agent') === [config('tracker.http.user_agent')]
        && $request->body() === '');

    $notice = ['version' => '0.7.0', 'url' => 'https://github.com/example/videtrack/releases/tag/v0.7.0'];

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('settings.instance.index'))
        ->assertInertia(fn (Assert $page) => $page->where('update', $notice));

    $this->get(route('about'))->assertInertia(fn (Assert $page) => $page->where('update', $notice));
});

test('the running release or an older one is no news, nor is a build from source', function (string $tag, string $running) {
    config(['tracker.version' => $running]);

    checkForUpdates(['tag_name' => $tag]);

    expect(app(AvailableUpdate::class)->find())->toBeNull();
})->with([
    'the same' => ['v0.6.0', '0.6.0'],
    'an older' => ['0.5.2', '0.6.0'],
    'from source' => ['v0.7.0', 'dev'],
    'not a version' => ['nightly', '0.6.0'],
]);

test('an answered refusal from GitHub is asked once, a server error a few times, and neither is news', function (int $status, int $asked) {
    checkForUpdates(['message' => 'API rate limit exceeded'], $status);

    Http::assertSentCount($asked);
    expect(app(AvailableUpdate::class)->find())->toBeNull();
})->with([
    'a limit' => [403, 1],
    'no releases' => [404, 1],
    'a server error' => [500, GitHubReleasesClient::TRIES],
]);

test('the check says what GitHub answered, at no level that asks for the admin', function (int $status, mixed $answer, string $said) {
    checkForUpdates($answer, $status);

    $lines = CheckLine::listFromStored(MaintenanceCheckState::query()->where('code', NewVersion::CODE)->sole()->result);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->level)->toBe(CheckLevel::Ok)
        ->and($lines[0]->state?->wording())->toBe($said);
})->with([
    'a release' => [200, ['tag_name' => 'v0.7.0'], 'v0.7.0'],
    'none yet' => [404, ['message' => 'Not Found'], 'No release published yet'],
    'a limit' => [403, ['message' => 'API rate limit exceeded'], 'GitHub refused the request (403).'],
    'a server error' => [503, [], 'GitHub answered 503; try again later.'],
]);

test('a server error that passes is asked again until GitHub answers', function () {
    Http::fake(['api.github.com/*' => Http::sequence()->push([], 502)->push(['tag_name' => 'v0.7.0'])]);

    app(MaintenanceChecks::class)->perform('run-1', [NewVersion::CODE]);

    expect(app(AvailableUpdate::class)->find()?->version)->toBe('0.7.0');
});

test('a source kept anywhere but GitHub, or the check switched off, asks nothing and says nothing', function () {
    checkForUpdates(['tag_name' => 'v0.7.0']);
    expect(app(AvailableUpdate::class)->find())->not->toBeNull();

    config(['tracker.check_for_updates' => false]);
    expect(app(MaintenanceRegistry::class)->applicable())->not->toHaveKey(NewVersion::CODE)
        ->and(app(AvailableUpdate::class)->find())->toBeNull();

    config(['tracker.check_for_updates' => true, 'tracker.source_url' => 'https://git.example.com/videtrack']);
    expect(app(MaintenanceRegistry::class)->applicable())->not->toHaveKey(NewVersion::CODE)
        ->and(app(AvailableUpdate::class)->find())->toBeNull();
});
