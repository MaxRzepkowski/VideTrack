<?php

use App\Tasks\Updates\GitHubReleasesClient;
use App\Tasks\Updates\UpdateCheck;
use App\Tasks\Updates\UpdateState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake();
    config([
        'tracker.version' => '0.6.0',
        'tracker.source_url' => 'https://github.com/example/videtrack',
        'tracker.check_for_updates' => true,
    ]);
});

/** GitHub answering `$answer` to whatever it is asked. */
function githubAnswers(mixed $answer, int $status = 200): void
{
    Http::fake(['api.github.com/*' => Http::response($answer, $status)]);
}

test('knowing asks nothing: before the first check the status is unchecked', function () {
    Http::preventStrayRequests();

    expect(app(UpdateCheck::class)->known())
        ->version->toBe('0.6.0')
        ->state->toBe(UpdateState::Unchecked)
        ->checkedAt->toBeNull();
});

test('a newer release on GitHub is said with its page and when it was asked', function () {
    githubAnswers(['tag_name' => 'v0.7.0']);

    $status = app(UpdateCheck::class)->check();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/example/videtrack/releases/latest'
        && $request->method() === 'GET'
        && $request->header('User-Agent') === [config('tracker.http.user_agent')]
        && $request->body() === '');
    expect($status)
        ->state->toBe(UpdateState::Behind)
        ->latest->toBe('0.7.0')
        ->url->toBe('https://github.com/example/videtrack/releases/tag/v0.7.0')
        ->checkedAt->toBe(now()->toIso8601String())
        ->and(app(UpdateCheck::class)->known())->toEqual($status);
});

test('the running release, an older one, a tag that is no version or none published is up to date', function (int $status, mixed $answer, ?string $latest) {
    githubAnswers($answer, $status);

    expect(app(UpdateCheck::class)->check())
        ->state->toBe(UpdateState::UpToDate)
        ->latest->toBe($latest)
        ->url->toBeNull()
        ->checkedAt->toBe(now()->toIso8601String());
})->with([
    'the same' => [200, ['tag_name' => 'v0.6.0'], '0.6.0'],
    'an older' => [200, ['tag_name' => '0.5.2'], '0.5.2'],
    'a tag that is no version' => [200, ['tag_name' => 'nightly'], 'nightly'],
    'none published' => [404, ['message' => 'Not Found'], null],
]);

test('an answered refusal is asked once, a server error a few times, and either is unanswered', function (int $status, int $asked) {
    githubAnswers(['message' => 'API rate limit exceeded'], $status);

    expect(app(UpdateCheck::class)->check())
        ->state->toBe(UpdateState::Unanswered)
        ->checkedAt->toBe(now()->toIso8601String());
    Http::assertSentCount($asked);
})->with([
    'a limit' => [403, 1],
    'a server error' => [500, GitHubReleasesClient::TRIES],
]);

test('a server error that passes is asked again until GitHub answers', function () {
    Http::fake(['api.github.com/*' => Http::sequence()->push([], 502)->push(['tag_name' => 'v0.7.0'])]);

    expect(app(UpdateCheck::class)->check()->state)->toBe(UpdateState::Behind);
    Http::assertSentCount(2);
});

test('an answer is kept longer than a failure, and GitHub is asked again only once either is gone', function (int $status, mixed $answer, int $keptHours) {
    githubAnswers($answer, $status);
    $check = app(UpdateCheck::class);

    $check->check();
    $this->travelTo(now()->addHours($keptHours)->subMinute());
    $check->check();
    Http::assertSentCount(1);

    $this->travelTo(now()->addMinutes(2));
    expect($check->known()->state)->toBe(UpdateState::Unchecked);
    $check->check();
    Http::assertSentCount(2);
})->with([
    'an answer' => [200, ['tag_name' => 'v0.7.0'], UpdateCheck::ANSWER_KEPT_HOURS],
    'a refusal' => [403, ['message' => 'API rate limit exceeded'], UpdateCheck::FAILURE_KEPT_HOURS],
]);

test('switched off, a source anywhere but GitHub, or a build from source asks nothing', function (array $config, UpdateState $state) {
    Http::preventStrayRequests();
    config($config);

    expect(app(UpdateCheck::class)->check()->state)->toBe($state)
        ->and(app(UpdateCheck::class)->known()->state)->toBe($state);
})->with([
    'switched off' => [['tracker.check_for_updates' => false], UpdateState::Off],
    'another host' => [['tracker.source_url' => 'https://git.example.com/videtrack'], UpdateState::Off],
    'from source' => [['tracker.version' => 'dev'], UpdateState::FromSource],
    'from source, switched off' => [['tracker.version' => 'dev', 'tracker.check_for_updates' => false], UpdateState::Off],
]);

test('a newer release found before the check was switched off is no longer said', function () {
    githubAnswers(['tag_name' => 'v0.7.0']);
    app(UpdateCheck::class)->check();

    config(['tracker.check_for_updates' => false]);

    expect(app(UpdateCheck::class)->known()->state)->toBe(UpdateState::Off);
});
