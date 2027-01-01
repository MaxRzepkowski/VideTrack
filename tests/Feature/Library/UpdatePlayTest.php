<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\StartRewatch;
use App\Actions\Library\UndoDrop;
use App\Actions\Library\UpdatePlay;
use App\Enums\PlayOutcome;
use App\Integrations\Import\Data\ImportDrop;
use App\Integrations\Import\Data\ImportPlay;
use App\Integrations\Import\Rows\MediaRow;
use App\Library\Data\PlayCorrection;
use App\Library\Events\PlayAmountChanged;
use App\Library\Events\PlayRedated;
use App\Library\LibraryStates;
use App\Library\PlayDatePrecision;
use App\Library\WatchedAt;
use App\Models\EarlierPlayDate;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Support\Payload;
use App\Support\StoredTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/*
 * Correcting one history entry: the date it is told by, and what follows
 * from it in the title's state and when a source tells its old date again.
 */

function redatePlay(User $user, Play $play, string $at): void
{
    app(UpdatePlay::class)->execute($user, $play, PlayCorrection::date(WatchedAt::at(StoredTime::of(CarbonImmutable::parse($at)))));
}

/** @param array<string, mixed> $backup */
function restoreBackup(User $user, array $backup): void
{
    Storage::disk('local')->put('imports/backup.json', json_encode($backup, JSON_THROW_ON_ERROR));
    runImportFile($user, 'videtrack', 'imports/backup.json');
}

/** @return list<string|null> the days of the user's entries, oldest first */
function daysOf(User $user): array
{
    return array_values($user->plays()->orderBy('watched_at')->orderBy('id')->get()
        ->map(fn (Play $play): ?string => $play->watched_at?->toDateString())->all());
}

test('an entry takes the date sent, in every form a viewing is logged with', function (string $at, ?string $stored) {
    $user = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $movie = MediaItem::factory()->movie()->create(['release_date' => '2015-06-01']);
    $play = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2016-01-01 12:00:00']);
    projectLibrary($user);

    $answer = $this->actingAs($user)->patchJson(route('ui.plays.update', $play), ['watched_at' => $at])->assertOk();

    $state = app(LibraryStates::class)->resolveItem($user, $movie);
    expect($play->refresh()->watched_at?->toDateTimeString())->toBe($stored)
        ->and($play->date_precision)->toBe(PlayDatePrecision::Exact)
        ->and($state->watched)->toBeTrue()
        ->and($state->watchedAt === null)->toBe($stored === null)
        ->and($answer->json('data.watchedAt') === null)->toBe($stored === null)
        ->and($answer->json("states.movie:{$movie->provider_ref}.watchedAt"))->toBe($answer->json('data.watchedAt'));
})->with([
    'a moment of its own' => ['2017-07-14T19:30:00Z', '2017-07-14 19:30:00'],
    'a time on the account\'s clock' => ['2017-07-14T21:30', '2017-07-14 19:30:00'],
    'the release date' => ['release', '2015-05-31 22:00:00'],
    'no date at all' => ['unknown', null],
]);

test('an entry without a date gets one', function () {
    $user = User::factory()->create();
    $play = Play::factory()->for($user)->for(MediaItem::factory()->movie())->create(['watched_at' => null]);
    projectLibrary($user);

    redatePlay($user, $play, '2016-05-01 20:00');

    expect(daysOf($user))->toBe(['2016-05-01']);
});

test('a refused correction changes nothing', function (array $body, string $field) {
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create(['release_date' => null]);
    $play = Play::factory()->for($user)->for($game)->create(['watched_at' => '2016-01-01 12:00:00', 'amount' => 600]);
    Event::fake([PlayRedated::class, PlayAmountChanged::class]);

    $this->actingAs($user)->patchJson(route('ui.plays.update', $play), $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($play->refresh()->watched_at?->toDateTimeString())->toBe('2016-01-01 12:00:00')
        ->and($play->amount)->toBe(600);
    Event::assertNotDispatched(PlayRedated::class);
    Event::assertNotDispatched(PlayAmountChanged::class);
})->with([
    'a date to come' => [['watched_at' => '2031-01-01'], 'watched_at'],
    'no date at all' => [['watched_at' => null], 'watched_at'],
    'nothing to correct' => [[], 'amount'],
    'a release nobody knows, beside hours that would stand' => [['watched_at' => 'release', 'amount' => 900], 'watched_at'],
]);

test('the date of someone else\'s entry cannot be changed', function () {
    $play = Play::factory()->for(User::factory())->for(MediaItem::factory()->movie())->create(['watched_at' => '2016-01-01 12:00:00']);
    projectEveryLibrary();

    $this->actingAs(User::factory()->create())->patchJson(route('ui.plays.update', $play), ['watched_at' => 'unknown'])->assertNotFound();

    expect($play->refresh()->watched_at)->not->toBeNull();
});

test('the hours and the date are corrected together, and each alone leaves the other', function () {
    $user = User::factory()->create();
    $play = Play::factory()->for($user)->for(MediaItem::factory()->game())->create(['watched_at' => '2016-01-01 12:00:00', 'amount' => 600]);
    $send = fn (array $body) => $this->actingAs($user)->patchJson(route('ui.plays.update', $play), $body)->assertOk();
    $facts = fn (): array => [$play->refresh()->watched_at?->toDateString(), $play->amount];

    $send(['watched_at' => '2017-01-01', 'amount' => 900]);
    expect($facts())->toBe(['2017-01-01', 900]);

    $send(['watched_at' => '2018-01-01']);
    expect($facts())->toBe(['2018-01-01', 900]);

    $send(['amount' => null]);
    expect($facts())->toBe(['2018-01-01', null]);
});

test('a new date is announced once, and the entry\'s own date sent back changes nothing', function () {
    $user = User::factory()->create();
    $play = Play::factory()->for($user)->for(MediaItem::factory()->movie())->create(['watched_at' => '2016-01-01 12:00:41']);
    Event::fake([PlayRedated::class]);

    redatePlay($user, $play, '2016-01-01 12:00');
    Event::assertNotDispatched(PlayRedated::class);
    expect($play->refresh()->watched_at?->toDateTimeString())->toBe('2016-01-01 12:00:41');

    redatePlay($user, $play, '2017-01-01 12:00');
    redatePlay($user, $play, '2017-01-01 12:00');

    Event::assertDispatchedTimes(PlayRedated::class, 1);
    Event::assertDispatched(PlayRedated::class, fn (PlayRedated $event): bool => $event->playId === $play->id
        && $event->watchedAt?->toDateString() === '2017-01-01'
        && $event->previous?->toDateString() === '2016-01-01');
});

test('an entry known by its day alone keeps it when the day is sent back, and takes an hour with another date', function () {
    $user = User::factory()->create(['preferences' => ['timezone' => 'America/New_York']]);
    $play = Play::factory()->for($user)->for(MediaItem::factory()->movie())->onDay('2026-02-01')->create();

    redatePlay($user, $play, '2026-02-01T00:00:00-05:00');
    expect($play->refresh()->date_precision)->toBe(PlayDatePrecision::Day);

    redatePlay($user, $play, '2026-02-01T21:00:00-05:00');
    expect($play->refresh()->date_precision)->toBe(PlayDatePrecision::Exact)
        ->and($play->watched_at?->toDateTimeString())->toBe('2026-02-02 02:00:00');
});

test('a viewing moved ahead of a drop leaves the title dropped, and behind it finished', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $drop = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2026-02-01', 'outcome' => PlayOutcome::Dropped]);
    $viewing = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2026-03-01']);
    projectLibrary($user);
    $status = fn (): ?string => app(LibraryStates::class)->resolveItem($user, $movie)->status?->value;

    expect($status())->toBeNull();

    redatePlay($user, $viewing, '2026-01-01');
    expect($status())->toBe('dropped');

    redatePlay($user, $drop, '2025-12-01');
    expect($status())->toBeNull();
});

test('an entry keeps its cycle when its new date is before the rewatch began', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    app(MarkWatched::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2021-01-01')));
    app(StartRewatch::class)->execute($user, $show);
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::now());
    $rewatched = $user->plays()->whereNotNull('watch_cycle_id')->sole();

    redatePlay($user, $rewatched, '2020-06-01');

    expect($rewatched->refresh()->cycleNumber())->toBe(2)
        ->and(app(LibraryStates::class)->resolveItem($user, $show)->watchedEpisodes)->toBe(1);
});

test('the statistics of a year follow the new date, also of an entry that is not the last', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create(['runtime' => 100]);
    $play = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2016-01-01']);
    Play::factory()->for($user)->for($movie)->create(['watched_at' => '2020-01-01']);
    projectLibrary($user);
    $page = fn (int $year): string => $this->actingAs($user)->getJson(route('ui.statistics.show', ['section' => 'activity', 'from' => "$year-01-01", 'to' => "$year-12-31"]))->assertOk()->getContent();
    $before = [$page(2016), $page(2017)];

    redatePlay($user, $play, '2017-01-01');

    expect($page(2016))->not->toBe($before[0])
        ->and($page(2017))->not->toBe($before[1]);
});

test('the same history imported again after a correction adds nothing', function (Closure $row, string $outcome) {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $rows = [$row($movie)];
    runFakeImport($user, $rows);
    $play = $user->plays()->sole();

    redatePlay($user, $play, '2018-08-08 20:00');
    redatePlay($user, $play, '2019-09-09 20:00');
    runFakeImport($user, $rows);

    expect($user->plays()->sole()->id)->toBe($play->id)
        ->and(daysOf($user))->toBe(['2019-09-09'])
        ->and($play->refresh()->outcome->value)->toBe($outcome);
})->with([
    'a viewing at its moment' => [fn (MediaItem $movie) => new MediaRow(subjectOf($movie), plays: [new ImportPlay(CarbonImmutable::parse('2016-01-01 18:00'))]), 'completed'],
    'a viewing on its day' => [fn (MediaItem $movie) => new MediaRow(subjectOf($movie), plays: [ImportPlay::onDay(Payload::day(2016, 1, 1))]), 'completed'],
    'a viewing without a date' => [fn (MediaItem $movie) => new MediaRow(subjectOf($movie), plays: [new ImportPlay]), 'completed'],
    'a drop' => [fn (MediaItem $movie) => new MediaRow(subjectOf($movie), drop: new ImportDrop(CarbonImmutable::parse('2016-01-01 18:00'))), 'dropped'],
]);

test('a drop under a later viewing is recognised by its old date', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $rows = [new MediaRow(subjectOf($movie), drop: new ImportDrop(CarbonImmutable::parse('2026-03-01')))];
    runFakeImport($user, $rows);
    redatePlay($user, $user->plays()->sole(), '2025-03-01');
    Play::factory()->for($user)->for($movie)->create(['watched_at' => '2026-02-01']);
    projectLibrary($user);

    runFakeImport($user, $rows);

    expect(daysOf($user))->toBe(['2025-03-01', '2026-02-01']);
});

test('another viewing at the old date is still one of its own', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $play = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2016-01-01 18:00:00']);
    projectLibrary($user);
    redatePlay($user, $play, '2017-01-01');
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2016-01-01 18:00')));

    runFakeImport($user, [new MediaRow(subjectOf($movie), plays: [new ImportPlay(CarbonImmutable::parse('2016-01-01 18:00'))])]);

    expect(daysOf($user))->toBe(['2016-01-01', '2017-01-01']);
});

test('a backup from before the correction does not bring the old date back', function (?string $before) {
    Storage::fake('local');
    $user = User::factory()->create();
    $play = Play::factory()->for($user)->for(MediaItem::factory()->movie())->create(['watched_at' => $before]);
    projectLibrary($user);
    $backup = backupOf($user);

    redatePlay($user, $play, '2017-01-01');
    restoreBackup($user, $backup);

    expect(daysOf($user))->toBe(['2017-01-01']);
})->with(['dated' => '2016-01-01 18:00:00', 'without a date' => null]);

test('a backup telling both the new date and another viewing at the old one restores the other', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $play = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2016-01-01 18:00:00']);
    projectLibrary($user);
    redatePlay($user, $play, '2017-01-01');
    $other = Play::factory()->for($user)->for($movie)->create(['watched_at' => '2016-01-01 18:00:00']);
    $backup = backupOf($user);
    $other->delete();
    projectLibrary($user);

    restoreBackup($user, $backup);
    restoreBackup($user, $backup);

    expect(daysOf($user))->toBe(['2016-01-01', '2017-01-01']);
});

test('a backup restores the other attempt told at the old date, when the corrected one differs', function () {
    Storage::fake('local');
    enableGamesModule();
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $plays = Play::factory()->for($user)->for($game);
    $play = $plays->create(['watched_at' => '2016-01-01 18:00:00', 'amount' => 600]);
    $other = $plays->create(['watched_at' => '2016-01-01 18:00:00', 'amount' => 900]);
    projectLibrary($user);
    $backup = backupOf($user);

    redatePlay($user, $play, '2017-01-01');
    app(UpdatePlay::class)->execute($user, $play, PlayCorrection::amount(700));
    $other->delete();
    projectLibrary($user);
    restoreBackup($user, $backup);
    restoreBackup($user, $backup);

    expect($user->plays()->orderBy('watched_at')->pluck('amount')->all())->toBe([900, 700]);
});

test('a backup keeps the corrected attempt for its own row when both are told', function () {
    Storage::fake('local');
    enableGamesModule();
    $user = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $plays = Play::factory()->for($user)->for($game);
    $other = $plays->create(['watched_at' => '2016-01-01 18:00:00', 'amount' => 900]);
    $play = $plays->create(['watched_at' => '2016-01-01 18:00:00', 'amount' => 600]);
    projectLibrary($user);
    redatePlay($user, $play, '2017-01-01');
    $backup = backupOf($user);

    app(UpdatePlay::class)->execute($user, $play, PlayCorrection::amount(700));
    $other->delete();
    projectLibrary($user);
    restoreBackup($user, $backup);
    restoreBackup($user, $backup);

    expect($user->plays()->orderBy('watched_at')->pluck('amount')->all())->toBe([900, 700]);
});

test('a viewing changed into a drop of another day is recognised by its old date', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $rows = [new MediaRow(subjectOf($movie), plays: [new ImportPlay(CarbonImmutable::parse('2016-01-01 18:00'))])];
    runFakeImport($user, $rows);

    app(DropAttempt::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2017-01-01 18:00')), playId: $user->plays()->sole()->id);
    runFakeImport($user, $rows);

    expect($user->plays()->sole()->outcome)->toBe(PlayOutcome::Dropped)
        ->and(daysOf($user))->toBe(['2017-01-01']);
});

test('a corrected drop taken back does not return under its old date', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $rows = [new MediaRow(subjectOf($movie), drop: new ImportDrop(CarbonImmutable::parse('2026-03-01')))];
    runFakeImport($user, $rows);

    redatePlay($user, $user->plays()->sole(), '2025-03-01');
    app(UndoDrop::class)->execute($user, $movie);
    runFakeImport($user, $rows);

    expect($user->plays()->count())->toBe(0);
});

test('a date once held is kept once, and goes with the entry', function () {
    $user = User::factory()->create();
    $play = Play::factory()->for($user)->for(MediaItem::factory()->movie())->create(['watched_at' => '2016-01-01']);
    projectLibrary($user);

    foreach (['2017-01-01', '2016-01-01', '2018-01-01'] as $at) {
        redatePlay($user, $play, $at);
    }

    expect(EarlierPlayDate::query()->pluck('watched_at')->map(fn ($at) => $at->toDateString())->all())->toBe(['2016-01-01', '2017-01-01']);

    $this->actingAs($user)->deleteJson(route('ui.plays.destroy', $play))->assertOk();

    expect(EarlierPlayDate::query()->count())->toBe(0);
});
