<?php

use App\Enums\TaskRunStatus;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\MediaSubject;
use App\Integrations\Import\ImportPostponed;
use App\Integrations\Import\ImportRun;
use App\Integrations\Import\Rows\MediaRow;
use App\Jobs\RunImport;
use App\Models\TaskRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * A catalog provider asking to be waited out while an import places its
 * titles: a short wait is slept through, a longer one postpones the run, and
 * a daily budget costs only the entry.
 */

/** TMDB asking to wait $seconds the first $times times the film is asked for, then answering. */
function tmdbBusy(int $seconds, int $times = 1): void
{
    $answers = Http::sequence();

    for ($busy = 0; $busy < $times; $busy++) {
        $answers->push([], 429, ['Retry-After' => (string) $seconds]);
    }

    Http::fake([
        '*/movie/603*' => $answers->push(jsonFixture('tmdb/movie')),
        ...providerDictionaryFakes(),
    ]);
}

/** The import job for one viewing of a film the library does not hold yet. */
function importOfOneFilm(User $user): RunImport
{
    return fakeImportJob($user, [new MediaRow(
        MediaSubject::direct('movie', 'tmdb', '603', 'The Matrix'),
        plays: [new ImportPlay(CarbonImmutable::parse('2026-03-01 21:00'))],
    )]);
}

/** Runs the job and the copies it hands over, $copies of them at most, and answers the last one run. */
function runWithCopies(RunImport $job, int $copies): RunImport
{
    app()->call([$job, 'handle']);

    for ($copy = 0; $copy < $copies && $job->handOver() instanceof RunImport; $copy++) {
        $job = $job->handOver();
        assert($job instanceof RunImport);
        app()->call([$job, 'handle']);
    }

    return $job;
}

test('a short wait is slept through, and the same title asked again', function () {
    Sleep::fake();
    tmdbBusy(ImportRun::LONGEST_WAIT_IN_PLACE_SECONDS);
    $user = User::factory()->create();

    app()->call([importOfOneFilm($user), 'handle']);

    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalSeconds === ImportRun::LONGEST_WAIT_IN_PLACE_SECONDS);
    expect($user->plays()->count())->toBe(1)
        ->and(TaskRun::query()->sole()->status)->toBe(TaskRunStatus::Success);
});

test('a longer wait, or short ones too many, postpones the run without giving up its entries', function (int $seconds, int $times) {
    Sleep::fake();
    tmdbBusy($seconds, $times);
    $user = User::factory()->create();
    $job = importOfOneFilm($user);

    app()->call([$job, 'handle']);

    $later = $job->handOver();
    expect($later)->toBeInstanceOf(RunImport::class)
        ->and($later instanceof RunImport ? $later->delay : null)->toBe($seconds)
        ->and(TaskRun::query()->sole()->status)->not->toBe(TaskRunStatus::Failure)
        ->and($user->plays()->count())->toBe(0);

    assert($later instanceof RunImport);
    app()->call([$later, 'handle']);

    expect($user->plays()->count())->toBe(1)
        ->and(TaskRun::query()->sole()->status)->toBe(TaskRunStatus::Success);
})->with([
    'a longer wait' => [ImportRun::LONGEST_WAIT_IN_PLACE_SECONDS + 1, 1],
    'short waits, one more than the run sleeps through' => [1, ImportRun::MOST_WAITS_IN_PLACE + 1],
]);

test('a run postponed as often as a run may be ends, saying a source asked to wait', function () {
    Sleep::fake();
    tmdbBusy(ImportPostponed::LONGEST_WAIT_SECONDS, RunImport::MOST_BUSY_WAITS + 1);
    $user = User::factory()->create();

    $last = runWithCopies(importOfOneFilm($user), RunImport::MOST_BUSY_WAITS);

    $run = TaskRun::query()->sole();
    expect($last->handOver())->toBeNull()
        ->and($run->status)->toBe(TaskRunStatus::Failure)
        ->and($run->summary)->toBe(__('import.catalog_busy_try_later'));
});

test('a wait past what a run is postponed for costs the entry, and the run goes on', function () {
    Sleep::fake();
    tmdbBusy(ImportPostponed::LONGEST_WAIT_SECONDS + 1);
    $user = User::factory()->create();
    $job = importOfOneFilm($user);

    app()->call([$job, 'handle']);

    $run = TaskRun::query()->sole();
    expect($job->handOver())->toBeNull()
        ->and($run->status)->toBe(TaskRunStatus::Success)
        ->and($run->summary)->toContain('skipped for another reason: 1')
        ->and($user->plays()->count())->toBe(0);
});
