<?php

use App\Actions\Library\MarkWatched;
use App\Enums\PlayOutcome;
use App\Enums\TaskRunStatus;
use App\Integrations\Import\Data\ImportDrop;
use App\Integrations\Import\Data\ImportInput;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Data\ImportSelection;
use App\Integrations\Import\Data\MediaSubject;
use App\Integrations\Import\ImportPostponed;
use App\Integrations\Import\ImportRun;
use App\Integrations\Import\Rows\MediaRow;
use App\Jobs\RunImport;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\TaskRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeImportSource;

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

test('the provider is checked for every row sharing a reference', function (bool $validFirst) {
    $user = User::factory()->create(['locale' => 'en']);
    $film = MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $valid = new MediaRow(subjectOf($film), plays: [new ImportPlay(CarbonImmutable::parse('2025-01-01'))]);
    $wrong = new MediaRow(MediaSubject::direct('movie', 'other', '603', 'Another film'), plays: [new ImportPlay(CarbonImmutable::parse('2025-01-02'))]);
    $run = runFakeImport($user, $validFirst ? [$valid, $wrong, $wrong] : [$wrong, $wrong, $valid]);

    expect($user->plays()->sole()->watched_at->toDateString())->toBe('2025-01-01')
        ->and($run->summary)->toContain('skipped for another reason: 2')
        ->and($run->errors)->toHaveCount(1);
})->with([true, false]);

test('a resumed import weighs a show drop against history outside its own task', function (string $resume) {
    tmdbBusy(30);
    $show = showWithRefs('1399', [1 => ['2011-04-17', '2011-04-24']]);
    $rows = [
        new MediaRow(subjectOf($show), drop: new ImportDrop(CarbonImmutable::parse('2025-01-01'))),
        new MediaRow(subjectOf(episodeOf($show, 1, 1)), plays: [new ImportPlay(CarbonImmutable::parse('2025-01-02'))]),
        new MediaRow(MediaSubject::direct('movie', 'tmdb', '603', 'The Matrix')),
    ];
    $user = User::factory()->create();
    $job = fakeImportJob($user, $rows);
    $payload = serialize($job);
    app()->call([$job, 'handle']);
    $later = $job->handOver();
    expect($later)->toBeInstanceOf(RunImport::class)
        ->and($user->plays()->count())->toBe(1);

    $other = episodeOf($show, 1, 2);
    $at = CarbonImmutable::parse('2025-01-03');
    if ($resume === 'another import') {
        runFakeImport($user, [new MediaRow(subjectOf($other), plays: [new ImportPlay($at)])]);
        FakeImportSource::$rows = $rows;
    } elseif ($resume === 'manual') {
        app(MarkWatched::class)->execute($user, $other, WatchedAt::at($at));
    }

    app()->call([$resume === 'restart' ? unserialize($payload) : $later, 'handle']);
    expect(TaskRun::query()->oldest('id')->firstOrFail()->status)->toBe(TaskRunStatus::Success);
    if (in_array($resume, ['manual', 'another import'], true)) {
        expect($user->plays()->count())->toBe(2)
            ->and($user->plays()->where('media_item_id', $other->id)->exists())->toBeTrue()
            ->and($user->plays()->where('outcome', PlayOutcome::Dropped->value)->exists())->toBeFalse();

        return;
    }

    $control = User::factory()->create();
    runFakeImport($control, $rows);
    $history = fn (User $account) => $account->plays()->orderBy('id')->get(['media_item_id', 'watch_cycle_id', 'outcome', 'watched_at'])->toArray();
    expect($control->plays()->where('outcome', PlayOutcome::Dropped->value)->sole()->media_item_id)->toBe($show->id)
        ->and($history($user))->toBe($history($control));
})->with(['handover', 'restart', 'manual', 'another import']);

test('a postponed backup pairs its own repeated plays and restores its open attempt', function () {
    Storage::fake('local');
    tmdbBusy(30);
    enableGamesModule();
    $game = MediaItem::factory()->game()->create();
    $position = ['type' => $game->type, 'provider' => $game->provider, 'ref' => $game->provider_ref];
    $play = [...$position, 'watched_at' => '2026-02-01', 'outcome' => 'completed', 'amount' => 300];
    $file = [
        'format' => 'videtrack-export',
        'version' => 1,
        'plays' => [$play, $play, ['type' => 'movie', 'provider' => 'tmdb', 'ref' => '603', 'watched_at' => '2026-03-01', 'outcome' => 'completed']],
        'statuses' => [[...$position, 'set_at' => '2026-01-01', 'status' => 'on_hold', 'progress' => 120]],
    ];
    $disk = Storage::disk('local');
    $disk->put('imports/test.json', json_encode($file, JSON_THROW_ON_ERROR));
    $user = User::factory()->create();
    $task = TaskRun::queueTask('import-videtrack', $user->id);
    $job = new RunImport($task, 'videtrack', ImportInput::file($disk->path('imports/test.json')), ImportSelection::everything());
    app()->call([$job, 'handle']);
    $disk->assertExists('imports/test.json');
    expect($user->plays()->count())->toBe(2);

    app()->call([$job->handOver(), 'handle']);
    $disk->assertMissing('imports/test.json');
    expect($task->refresh()->status)->toBe(TaskRunStatus::Success)
        ->and($user->plays()->count())->toBe(3)
        ->and($user->mediaStates()->sole()->progress)->toBe(120);
});
