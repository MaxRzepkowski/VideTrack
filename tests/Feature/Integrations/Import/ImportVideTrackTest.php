<?php

use App\Accounts\Preferences\NotificationEvent;
use App\Accounts\Preferences\UserPreferences;
use App\Actions\Library\LogProgress;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\ResumeAttempt;
use App\Actions\Library\SetFollow;
use App\Actions\Library\StartRewatch;
use App\Actions\Library\UndoDrop;
use App\Actions\Tracking\HideEvent;
use App\Catalog\Data\MediaSummary;
use App\Catalog\MatureContent;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\ProviderRegistry;
use App\Catalog\TitleStore;
use App\Enums\FollowMode;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Enums\TaskRunStatus;
use App\Jobs\RunImport;
use App\Library\Events\PlayRecorded;
use App\Library\Events\RatingChanged;
use App\Library\LibraryStates;
use App\Library\PlayDatePrecision;
use App\Library\WatchedAt;
use App\Models\CatalogEvent;
use App\Models\Company;
use App\Models\Favorite;
use App\Models\HiddenEvent;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\MediaUserState;
use App\Models\Person;
use App\Models\Play;
use App\Models\Rating;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\WatchCycle;
use App\Tracking\Surface;
use App\Tracking\TrackingSource;
use App\Users\Statistics\PeriodMarks;
use App\Users\Statistics\StatisticsPeriod;
use App\Users\Statistics\TitleMark;
use App\Users\Statistics\UserHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * @param  array<string, mixed>  $data
 */
function runVideTrackImport(User $user, array $data): TaskRun
{
    Storage::fake('local');
    Storage::disk('local')->put('imports/test.json', (string) json_encode($data));

    return runImportFile($user, 'videtrack', 'imports/test.json');
}

/**
 * @param  array<string, mixed>  $sections
 * @return array<string, mixed>
 */
function videTrackExportFile(array $sections): array
{
    return [
        'format' => 'videtrack-export',
        'version' => 1,
        'exported_at' => now()->toIso8601String(),
        'username' => 'someone',
        'plays' => [],
        'ratings' => [],
        'favorites' => [],
        'statuses' => [],
        'lists' => [],
        ...$sections,
    ];
}

test('the import page renders', function () {
    $this->actingAs(User::factory()->create())
        ->get('/settings/import')
        ->assertOk();
});

test('uploading an export queues the import job with a pending task run', function () {
    Queue::fake();
    Storage::fake('local');

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/settings/import', [
            'source' => 'videtrack',
            'file' => UploadedFile::fake()->createWithContent('backup.json', '{}'),
        ])
        ->assertRedirect();

    Queue::assertPushed(RunImport::class);

    expect(TaskRun::query()->where('name', 'import-videtrack')->where('user_id', $user->id)->exists())->toBeTrue();
});

test('the upload requires a file and a known source', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('settings.import.store'), ['source' => 'no-such-service'])
        ->assertSessionHasErrors(['source', 'file']);
});

test('a full export round-trips into a fresh account', function () {
    $owner = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $episode = MediaItem::query()->where('type', 'episode')->orderBy('number')->firstOrFail();

    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-02-01 21:00:00']);
    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $episode->id, 'watched_at' => '2026-02-02 21:00:00']);
    Rating::factory()->create([
        'user_id' => $owner->id, 'media_item_id' => $movie->id, 'rating' => 9,
        'created_at' => '2026-02-03 12:00:00', 'updated_at' => '2026-02-03 12:00:00',
    ]);
    Favorite::query()->create([
        'user_id' => $owner->id, 'media_item_id' => $show->id,
        'created_at' => '2026-02-04 08:30:00', 'updated_at' => '2026-02-04 08:30:00',
    ]);
    MediaUserState::factory()->create(['user_id' => $owner->id, 'media_item_id' => $show->id, 'status' => MediaUserStatus::OnHold]);
    projectEveryLibrary();
    $owner->watchlist()->items()->create(['media_item_id' => $movie->id, 'position' => 1]);
    $list = $owner->lists()->create(['title' => 'Best of', 'description' => null, 'is_public' => true]);
    $list->items()->create(['media_item_id' => $episode->id, 'position' => 1]);

    $export = backupOf($owner);

    $target = User::factory()->create();
    $taskRun = runVideTrackImport($target, $export);

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($taskRun->summary)->toContain('Processed 9 entries.', 'plays: 2', 'ratings: 1', 'favorites: 1', 'statuses: 1', 'list items: 2', 'unrecognized entries: 0, skipped for another reason: 0')
        ->and($target->plays()->count())->toBe(2)
        ->and($target->ratings()->firstOrFail()->rating)->toBe(9)
        ->and($target->favorites()->firstOrFail()->media_item_id)->toBe($show->id)
        ->and($target->mediaStates()->firstOrFail()->status)->toBe(MediaUserStatus::OnHold)
        ->and($target->watchlist()->items()->pluck('media_item_id')->all())->toBe([$movie->id])
        ->and($target->lists()->where('title', 'Best of')->firstOrFail()->items()->pluck('media_item_id')->all())->toBe([$episode->id]);

    // rated_at / favorited_at travel through the export, so activity feeds
    // on the new account show the original dates.
    expect($target->ratings()->firstOrFail()->created_at?->toDateTimeString())->toBe('2026-02-03 12:00:00')
        ->and($target->favorites()->firstOrFail()->created_at?->toDateTimeString())->toBe('2026-02-04 08:30:00');

    // No provider calls were needed: every position was already persisted.
    Storage::disk('local')->assertMissing('imports/test.json');
});

test('a backup follows the identities of a renumbered episode and season on restore', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $owner = User::factory()->create();
    $old = episodeOf($show, 1, 2);
    $season = seasonOf($show, 1);
    app(MarkWatched::class)->execute($owner, $old, WatchedAt::releaseDate());
    Rating::factory()->for($owner)->for($season, 'mediaItem')->create();
    ListItem::factory()->for($owner->watchlist(), 'list')->for($old, 'mediaItem')->create();
    $backup = backupOf($owner);
    expect($backup['plays'][0]['source_id'])->toBe($old->source_id)
        ->and($backup['ratings'][0]['source_id'])->toBe($season->source_id);

    $seasons[3] = array_replace($seasons[1], ['season_number' => 3]);
    $seasons[3]['episodes'][1]['episode_number'] = 4;
    unset($seasons[1]);
    Cache::flush();
    app(TitleStore::class)->refresh($show, 'en');
    $reader = User::factory()->create();
    runVideTrackImport($reader, $backup);

    expect($reader->plays()->sole()->mediaItem->provider_ref)->toBe('1399:3:4')
        ->and($reader->ratings()->sole()->media_item_id)->toBe($season->id)
        ->and($reader->watchlist()->items()->sole()->media_item_id)->toBe($old->id);
});

test('a fresh restore checks the newly fetched tree before trusting a reused number', function () {
    $season = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season);
    $user = User::factory()->create();
    $entry = ['type' => 'episode', 'provider' => 'tmdb', 'ref' => '1399:1:1', 'watched_at' => '2025-01-02T10:00:00Z', 'outcome' => 'completed'];
    $run = runVideTrackImport($user, videTrackExportFile(['plays' => [
        $entry + ['source_id' => '63057'],
        $entry + ['source_id' => '999999'],
        $entry,
    ]]));

    expect($run->summary)->toContain('unrecognized entries: 1')
        ->and($user->plays()->with('mediaItem')->get()->pluck('mediaItem.provider_ref')->all())
        ->toEqualCanonicalizing(['1399:1:2', '1399:1:1']);
});

test('a restore looks for a missing id before falling back to an old position', function (bool $legacy) {
    $seasons = tmdbShowSeasons();
    $original = array_pop($seasons[1]['episodes']);
    $show = changingShow($seasons);
    $first = episodeOf($show, 1, 1);
    if ($legacy) {
        $first->update(['source_id' => null]);
    }
    $seasons[1]['episodes'][] = $original;
    Cache::flush();
    $user = User::factory()->create();
    runVideTrackImport($user, videTrackExportFile(['plays' => [[
        'type' => 'episode', 'provider' => 'tmdb', 'ref' => '1399:1:1', 'source_id' => '63057',
        'watched_at' => '2025-01-02T10:00:00Z', 'outcome' => 'completed',
    ]]]));

    expect($user->plays()->sole()->mediaItem->provider_ref)->toBe('1399:1:2')
        ->and($first->plays()->count())->toBe(0);
})->with(['legacy position' => true, 'another episode at the position' => false]);

test('a local archive number alone cannot place an episode from another library', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $owner = User::factory()->create();
    app(MarkWatched::class)->execute($owner, $old, WatchedAt::releaseDate());
    array_pop($seasons[1]['episodes']);
    Cache::flush();
    app(TitleStore::class)->refresh($show, 'en');
    $backup = backupOf($owner);
    $reader = User::factory()->create();
    $backup['plays'][0]['ref'] = 'archived-999999';
    runVideTrackImport($reader, $backup);
    expect($reader->plays()->sole()->media_item_id)->toBe($old->id);

    $backup['plays'][0]['ref'] = $old->refresh()->provider_ref;
    unset($backup['plays'][0]['source_id']);
    $another = User::factory()->create();
    $run = runVideTrackImport($another, $backup);
    expect($another->plays()->exists())->toBeFalse()
        ->and($run->summary)->toContain('unrecognized entries: 1');
});

test('two lists of one title come back as two lists, each with its own titles, and a second restore adds nothing', function () {
    $owner = User::factory()->create();
    $first = MediaItem::factory()->movie()->create();
    $second = MediaItem::factory()->movie()->create();
    $third = MediaItem::factory()->movie()->create();
    // The Backlog travels under its shown name; a custom list of that name is still the first of its title.
    ListItem::factory()->for($owner->watchlist(), 'list')->for($first, 'mediaItem')->create();
    $watched = MediaList::factory()->for($owner)->private()->create(['title' => '2024', 'description' => 'Watched', 'position' => 1]);
    ListItem::factory()->for($watched, 'list')->for($first, 'mediaItem')->create();
    $planned = MediaList::factory()->for($owner)->create(['title' => '2024', 'description' => 'Planned', 'position' => 2]);
    ListItem::factory()->for($planned, 'list')->for($second, 'mediaItem')->create();
    $named = MediaList::factory()->for($owner)->create(['title' => __('common.backlog'), 'position' => 3]);
    ListItem::factory()->for($named, 'list')->for($third, 'mediaItem')->create();

    $export = backupOf($owner);
    $target = User::factory()->create();
    runVideTrackImport($target, $export);
    runVideTrackImport($target, $export);

    $restored = $target->lists()->where('title', '2024')->orderBy('position')->orderBy('id')->get();

    expect($restored)->toHaveCount(2)
        ->and($restored[0]->description)->toBe('Watched')
        ->and($restored[0]->items()->pluck('media_item_id')->all())->toBe([$first->id])
        ->and($restored[1]->description)->toBe('Planned')
        ->and($restored[1]->is_public)->toBeTrue()
        ->and($restored[1]->items()->pluck('media_item_id')->all())->toBe([$second->id])
        ->and($target->lists()->where('title', __('common.backlog'))->whereNull('system_key')->count())->toBe(1);
});

test('what the import writes is announced as coming from an import', function () {
    Event::fake([PlayRecorded::class, RatingChanged::class]);

    $owner = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();

    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-02-01 21:00:00']);
    Rating::factory()->create(['user_id' => $owner->id, 'media_item_id' => $movie->id, 'rating' => 9]);

    runVideTrackImport(User::factory()->create(), backupOf($owner));

    Event::assertDispatched(PlayRecorded::class, fn (PlayRecorded $e): bool => $e->source->value() === 'import:videtrack');
    Event::assertDispatched(RatingChanged::class, fn (RatingChanged $e): bool => $e->source->value() === 'import:videtrack');
});

test('progress counters round-trip: play amounts and open-attempt positions', function () {
    enableMangaModule();
    enableGamesModule();

    $owner = User::factory()->create();
    $finishedGame = MediaItem::factory()->game()->create();
    $reading = MediaItem::factory()->manga()->create();

    // A completed game with frozen hours, and a manga mid-read at
    // chapter 120 — both counters must survive the trip.
    Play::factory()->create([
        'user_id' => $owner->id,
        'media_item_id' => $finishedGame->id,
        'watched_at' => '2026-02-01 21:00:00',
        'amount' => 3120,
    ]);
    MediaUserState::factory()->create([
        'user_id' => $owner->id,
        'media_item_id' => $reading->id,
        'status' => MediaUserStatus::InProgress,
        'progress' => 120,
    ]);
    projectEveryLibrary();

    $export = backupOf($owner);

    expect($export['plays'][0]['amount'])->toBe(3120)
        ->and($export['statuses'][0]['progress'])->toBe(120);

    $target = User::factory()->create();
    $taskRun = runVideTrackImport($target, $export);

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($target->plays()->firstOrFail()->amount)->toBe(3120)
        ->and($target->mediaStates()->firstOrFail()->status)->toBe(MediaUserStatus::InProgress)
        ->and($target->mediaStates()->firstOrFail()->progress)->toBe(120);
});

test('the version one export adds a cycle only to explicit rewatch plays', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2025-01-01']]);
    $episode = $show->children()->firstOrFail()->children()->firstOrFail();

    Play::factory()->create([
        'user_id' => $user->id,
        'media_item_id' => $episode->id,
        'watched_at' => '2026-01-01 20:00:00',
    ]);
    $cycle = WatchCycle::factory()->create([
        'user_id' => $user->id,
        'media_item_id' => $show->id,
        'number' => 2,
        'started_at' => '2026-02-01 20:00:00',
    ]);
    Play::factory()->create([
        'user_id' => $user->id,
        'media_item_id' => $episode->id,
        'watch_cycle_id' => $cycle->id,
        'watched_at' => '2026-02-01 20:00:00',
    ]);
    projectEveryLibrary();

    $export = backupOf($user);

    expect($export['version'])->toBe(1)
        ->and($export['plays'])->toHaveCount(2)
        ->and($export['plays'][0])->not->toHaveKey('cycle')
        ->and($export['plays'][1]['cycle'])->toBe(2);
});

test('rewatch cycles round-trip idempotently while a file without cycles stays in the baseline cycle', function () {
    $owner = User::factory()->create();
    $show = makeShowTree([1 => ['2025-01-01', '2025-01-08']]);

    app(MarkWatched::class)->execute($owner, $show, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));
    app(StartRewatch::class)->execute($owner, $show);
    // The same item and timestamp in two cycles are two distinct facts.
    app(MarkWatched::class)->execute($owner, $show, WatchedAt::at(CarbonImmutable::parse('2026-01-01')));

    $export = backupOf($owner);
    $target = User::factory()->create();
    $first = runVideTrackImport($target, $export);
    $cycle = WatchCycle::query()->where('user_id', $target->id)->firstOrFail();
    $state = app(LibraryStates::class)->resolve($target, [
        new MediaSummary(type: 'show', ref: $show->provider_ref, provider: $show->provider, title: $show->title),
    ])["show:{$show->provider_ref}"];

    expect($first->status)->toBe(TaskRunStatus::Success)
        ->and($target->plays()->count())->toBe(4)
        ->and($target->plays()->whereNull('watch_cycle_id')->count())->toBe(2)
        ->and($target->plays()->where('watch_cycle_id', $cycle->id)->count())->toBe(2)
        ->and($cycle->number)->toBe(2)
        // When the rerun began, not when its first viewing is dated.
        ->and($cycle->started_at->toDateString())->toBe('2026-10-10')
        ->and($state->cycle)->toBe(2)
        ->and($state->completedCycles)->toBe(2)
        ->and($state->watched)->toBeTrue();

    $second = runVideTrackImport($target, $export);

    expect($second->summary)->toContain('plays: 0')
        ->and($target->plays()->count())->toBe(4)
        ->and(WatchCycle::query()->where('user_id', $target->id)->count())->toBe(1);

    // A file without a cycles section or cycle numbers.
    $oldExport = $export;
    unset($oldExport['cycles']);
    $oldExport['plays'] = array_values(array_filter(
        $oldExport['plays'],
        fn (array $play): bool => ! isset($play['cycle']),
    ));
    $legacyTarget = User::factory()->create();

    runVideTrackImport($legacyTarget, $oldExport);
    runVideTrackImport($legacyTarget, $oldExport);

    expect($legacyTarget->plays()->count())->toBe(2)
        ->and($legacyTarget->plays()->whereNotNull('watch_cycle_id')->exists())->toBeFalse()
        ->and(WatchCycle::query()->where('user_id', $legacyTarget->id)->exists())->toBeFalse();

    // A file whose plays carry their cycle's number but which has no cycles
    // section: the cycle is made by its first viewing, started on its day.
    $numberedOnly = $export;
    unset($numberedOnly['cycles']);
    $numberedTarget = User::factory()->create();

    runVideTrackImport($numberedTarget, $numberedOnly);
    $made = WatchCycle::query()->where('user_id', $numberedTarget->id)->sole();

    expect($made->number)->toBe(2)
        ->and($made->started_at->toDateString())->toBe('2026-01-01')
        ->and($numberedTarget->plays()->where('watch_cycle_id', $made->id)->count())->toBe(2);
});

test('importing never overwrites existing entries and stays idempotent', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();

    Rating::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'rating' => 5]);
    Play::factory()->create(['user_id' => $user->id, 'media_item_id' => $movie->id, 'watched_at' => '2026-03-01 20:00:00']);

    $file = videTrackExportFile([
        'plays' => [
            ['type' => 'movie', 'provider' => 'tmdb', 'ref' => $movie->provider_ref, 'watched_at' => '2026-03-01T20:00:00+00:00', 'outcome' => 'completed'],
            ['type' => 'movie', 'provider' => 'tmdb', 'ref' => $movie->provider_ref, 'watched_at' => '2026-03-05T20:00:00+00:00', 'outcome' => 'completed'],
        ],
        'ratings' => [
            ['type' => 'movie', 'provider' => 'tmdb', 'ref' => $movie->provider_ref, 'rating' => 9],
        ],
    ]);

    $first = runVideTrackImport($user, $file);

    expect($first->summary)->toContain('plays: 1', 'ratings: 0')
        ->and($user->plays()->count())->toBe(2)
        ->and($user->ratings()->firstOrFail()->rating)->toBe(5);

    $second = runVideTrackImport($user, $file);

    expect($second->summary)->toContain('plays: 0', 'ratings: 0')
        ->and($user->plays()->count())->toBe(2);
});

test('entries without a matching provider are skipped and tallied', function () {
    $user = User::factory()->create();

    $taskRun = runVideTrackImport($user, videTrackExportFile([
        'favorites' => [
            ['type' => 'game', 'provider' => 'igdb', 'ref' => '1942', 'title' => 'The Witcher 3'],
        ],
    ]));

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($taskRun->summary)->toContain('unrecognized entries: 0, skipped for another reason: 1')
        ->and($taskRun->errors)->toContain('The Witcher 3: no provider for [igdb:game] on this instance.')
        ->and($user->favorites()->count())->toBe(0);
});

test('a play whose watched_at is missing or broken is skipped, neither dated to the import nor kept without a date', function () {
    $user = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();

    $taskRun = runVideTrackImport($user, videTrackExportFile([
        'plays' => [
            ['type' => 'movie', 'provider' => 'tmdb', 'ref' => $movie->provider_ref, 'watched_at' => ''],
            ['type' => 'movie', 'provider' => 'tmdb', 'ref' => $movie->provider_ref],
        ],
    ]));

    expect($taskRun->summary)->toContain('unrecognized entries: 0, skipped for another reason: 2')
        ->and($user->plays()->count())->toBe(0);
});

test('a file that is not a VideTrack export fails the task run', function () {
    $user = User::factory()->create();

    $taskRun = runVideTrackImport($user, ['some' => 'thing']);

    expect($taskRun->status)->toBe(TaskRunStatus::Failure)
        ->and($taskRun->summary)->toBe('The file is not a VideTrack export.');
});

test('a broken entry is reported by its title or its place in the file, in the user\'s language, and nothing else of it', function () {
    $user = User::factory()->create(['locale' => 'pl']);
    $movie = MediaItem::factory()->movie()->create();

    $run = runVideTrackImport($user, videTrackExportFile([
        'plays' => [
            ['type' => 'movie', 'provider' => 'tmdb', 'ref' => $movie->provider_ref, 'title' => 'Sicario', 'watched_at' => ''],
            ['watched_at' => '2026-03-01T20:00:00+00:00', 'note' => 'a private remark'],
        ],
    ]));

    expect($run->summary)->toContain('nierozpoznane wpisy: 1, pominięte z innego powodu: 1')
        ->and($run->errors)->toBe(['Sicario: wpis nie ma poprawnej daty obejrzenia.', 'plays #2: brak typu, dostawcy albo ref.']);
});

test('a creator on a list from a provider this instance lacks is skipped, not stored', function () {
    $user = User::factory()->create();

    $taskRun = runVideTrackImport($user, videTrackExportFile([
        'lists' => [[
            'title' => 'Directors',
            'items' => [
                ['type' => 'person', 'provider' => 'nowhere', 'ref' => '42', 'title' => 'Some Director', 'added_at' => null],
                ['type' => 'company', 'kind' => 'network', 'provider' => 'nowhere', 'ref' => '7', 'title' => 'Some Network', 'added_at' => null],
            ],
        ]],
    ]));

    expect($taskRun->status)->toBe(TaskRunStatus::Success)
        ->and($taskRun->summary)->toContain('unrecognized entries: 0, skipped for another reason: 2')
        ->and(Person::query()->count())->toBe(0)
        ->and(Company::query()->count())->toBe(0);
});

test('a restored entry keeps where it first came in; one from an older file is the backup\'s', function () {
    $owner = User::factory()->create();
    $scrobbled = MediaItem::factory()->movie()->create();
    $unknown = MediaItem::factory()->movie()->create();

    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $scrobbled->id, 'watched_at' => '2026-02-01 21:00:00', 'source' => 'scrobble:jellyfin']);
    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $unknown->id, 'watched_at' => '2026-02-02 21:00:00']);
    Play::factory()->dropped()->create(['user_id' => $owner->id, 'media_item_id' => MediaItem::factory()->movie()->create()->id, 'watched_at' => '2026-02-03 21:00:00', 'source' => 'api']);
    projectLibrary($owner);

    $export = backupOf($owner);

    expect(collect($export['plays'])->pluck('source')->all())->toBe(['scrobble:jellyfin', null, 'api']);

    // A source this version cannot read restores as the backup's own, too.
    $export['plays'][0]['source'] = 'carrier-pigeon';
    $target = User::factory()->create();
    runVideTrackImport($target, $export);
    expect($target->plays()->orderBy('watched_at')->pluck('source')->all())->toBe(['import:videtrack', 'import:videtrack', 'api']);

    $kept = User::factory()->create();
    runVideTrackImport($kept, backupOf($owner));
    // A dropped entry keeps its own as well.
    expect($kept->plays()->orderBy('watched_at')->pluck('source')->all())->toBe(['scrobble:jellyfin', 'import:videtrack', 'api']);
});

test('a viewing dated by its day alone round-trips as a day, one dated to the moment as a moment', function () {
    $owner = User::factory()->create();
    $byDay = MediaItem::factory()->movie()->create();
    $byMoment = MediaItem::factory()->movie()->create();

    Play::factory()->onDay('2026-02-01')->create(['user_id' => $owner->id, 'media_item_id' => $byDay->id]);
    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $byMoment->id, 'watched_at' => '2026-02-02 21:00:00']);
    projectLibrary($owner);

    $export = backupOf($owner);

    expect(collect($export['plays'])->pluck('date_precision')->all())->toBe(['day', null]);

    $target = User::factory()->create();
    runVideTrackImport($target, $export);
    expect($target->plays()->orderBy('watched_at')->get()->map(fn (Play $play): PlayDatePrecision => $play->date_precision)->all())
        ->toBe([PlayDatePrecision::Day, PlayDatePrecision::Exact]);
});

test('a viewing an older backup kept at Trakt\'s word for an unknown date comes back without one', function () {
    $owner = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $movie->id, 'watched_at' => null, 'source' => 'import:trakt']);
    projectLibrary($owner);

    $export = backupOf($owner);
    $export['plays'][0]['watched_at'] = '1970-01-01T00:00:00+00:00';

    runVideTrackImport($owner, $export);

    expect($owner->plays()->sole()->watched_at)->toBeNull();
});

test('entries without a date round-trip as they are, once, and a drop of them taken back stays gone', function () {
    $owner = User::factory()->create();
    [$movie, $dropped] = MediaItem::factory()->movie()->count(2)->create();
    Play::factory()->count(2)->create(['user_id' => $owner->id, 'media_item_id' => $movie->id, 'watched_at' => null]);
    Play::factory()->dropped()->create(['user_id' => $owner->id, 'media_item_id' => $dropped->id, 'watched_at' => null]);
    projectLibrary($owner);
    $export = backupOf($owner);

    expect(collect($export['plays'])->pluck('watched_at')->all())->toBe([null, null, null]);

    $target = User::factory()->create();
    runVideTrackImport($target, $export);
    runVideTrackImport($target, $export);

    expect($target->plays()->where('media_item_id', $movie->id)->whereNull('watched_at')->count())->toBe(2)
        ->and($target->plays()->where('media_item_id', $dropped->id)->sole()->outcome)->toBe(PlayOutcome::Dropped);

    app(UndoDrop::class)->execute($target, $dropped);
    runVideTrackImport($target, $export);

    expect($target->plays()->where('media_item_id', $dropped->id)->exists())->toBeFalse();
});

test('the profile and the settings the owner chose round-trip into a fresh account', function () {
    $owner = User::factory()->create(['bio' => 'Films first.', 'locale' => 'pl', 'is_private' => true, 'preferences' => [
        'timezone' => 'Europe/Warsaw',
        'calendar_dropped' => false,
        'up_next_sort' => 'title',
        'reading_cover' => 'series',
        'type_sources' => ['movie' => ['calendar' => ['backlog'], 'countdowns' => ['backlog']]],
        UserPreferences::DETECTED_TIMEZONE => 'Europe/Berlin',
    ]]);

    $export = backupOf($owner);

    expect(array_column($export['preferences'], 'key'))->not->toContain(UserPreferences::DETECTED_TIMEZONE)
        ->and(array_column($export['profile'], 'key'))->toBe(['bio', 'locale', 'is_private']);

    $target = User::factory()->create(['locale' => null]);
    $run = runVideTrackImport($target, $export);
    $target->refresh();

    expect($run->status)->toBe(TaskRunStatus::Success)
        ->and($run->summary)->toContain('8 settings restored.')
        ->and($target->only(['bio', 'locale', 'is_private']))->toBe(['bio' => 'Films first.', 'locale' => 'pl', 'is_private' => true])
        ->and(Arr::except($target->preferences->toStored(), [UserPreferences::DETECTED_TIMEZONE]))
        ->toEqualCanonicalizing(Arr::except($owner->preferences->toStored(), [UserPreferences::DETECTED_TIMEZONE]));
});

test('a restored backup fills only what the account has not changed', function () {
    $target = User::factory()->create(['bio' => 'Mine.', 'is_private' => false, 'preferences' => [
        // Saved by a whole form, still the default: not a choice of its own.
        'calendar_dropped' => true,
        'timezone' => 'Asia/Tokyo',
        'type_sources' => ['movie' => ['notifications' => ['followed']]],
    ]]);

    runVideTrackImport($target, videTrackExportFile([
        'profile' => [['key' => 'bio', 'value' => 'From the backup.'], ['key' => 'is_private', 'value' => true]],
        'preferences' => [
            ['key' => 'calendar_dropped', 'value' => false],
            ['key' => 'timezone', 'value' => 'Europe/Warsaw'],
            ['key' => 'type_sources', 'value' => [
                'movie' => ['notifications' => ['backlog']],
                'show' => ['notifications' => ['backlog']],
            ]],
        ],
    ]));
    $target->refresh();

    expect($target->bio)->toBe('Mine.')
        ->and($target->is_private)->toBeTrue()
        ->and($target->preferences->toStored())->toMatchArray([
            'calendar_dropped' => false,
            'timezone' => 'Asia/Tokyo',
            'type_sources' => ['movie' => ['notifications' => ['followed']], 'show' => ['notifications' => ['backlog']]],
        ]);
});

test('a setting this instance does not take is skipped by its name, the rest restores', function () {
    $user = User::factory()->create();

    $run = runVideTrackImport($user, videTrackExportFile([
        'profile' => [['key' => 'email', 'value' => 'someone@example.com'], ['key' => 'locale', 'value' => 'tlh'], ['key' => 'is_private', 'value' => 'yes']],
        'preferences' => [
            ['key' => 'a_newer_setting', 'value' => true],
            ['key' => 'type_sources.*', 'value' => ['movie' => true]],
            ['key' => 'up_next_sort', 'value' => 'sideways'],
            ['key' => 'reading_pace_pages', 'value' => 80],
            ['value' => true],
        ],
    ]));

    expect($run->summary)->toContain('unrecognized entries: 0, skipped for another reason: 7', '1 setting restored.')
        ->and($run->errors)->toBe([
            'email: a setting this instance does not take.',
            'locale: a setting this instance does not take.',
            'is_private: a setting this instance does not take.',
            'a_newer_setting: a setting this instance does not take.',
            'type_sources.*: a setting this instance does not take.',
            'up_next_sort: a setting this instance does not take.',
            'preferences #5: no setting name or value.',
        ])
        ->and($user->refresh()->preferences->toStored())->toBe(['reading_pace_pages' => 80])
        ->and($user->locale)->toBeNull()
        ->and($user->is_private)->toBeFalse();
});

test('the events hidden from the calendar round-trip, and one this instance does not know stays visible without a word', function () {
    $owner = User::factory()->create();
    [$showcase, $direct] = CatalogEvent::factory()->count(2)->create();
    app(HideEvent::class)->execute($owner, $showcase);
    app(HideEvent::class)->execute($owner, $direct);

    $export = backupOf($owner);
    $export['hidden_events'][1]['ref'] = 'unknown-of-alex';

    $target = User::factory()->create();
    $run = runVideTrackImport($target, $export);
    $again = runVideTrackImport($target, $export);

    expect($run->status)->toBe(TaskRunStatus::Success)
        ->and($run->summary)->toContain('1 hidden event restored.')
        ->and($run->errors)->toBeEmpty()
        ->and(HiddenEvent::query()->where('user_id', $target->id)->pluck('catalog_event_id')->all())->toBe([$showcase->id])
        ->and($again->summary)->not->toContain('hidden event');
});

test('a hidden event without its coordinates is skipped by its place in the file', function () {
    $run = runVideTrackImport(User::factory()->create(), videTrackExportFile(['hidden_events' => [['provider' => 'igdb']]]));

    expect($run->errors)->toBe(['hidden_events #1: no provider or ref of the event.']);
});

test('a backup keeps both summer evening viewings even when their local and UTC clocks overlap', function () {
    instanceTimezone('Europe/Warsaw');
    $owner = User::factory()->create();
    $movie = MediaItem::factory()->movie()->create();
    foreach (['18:00', '20:00'] as $time) {
        Play::factory()->create(['user_id' => $owner->id, 'media_item_id' => $movie->id, 'watched_at' => "2026-07-12 $time", 'source' => 'api']);
    }
    projectLibrary($owner);

    $file = backupOf($owner);
    $target = User::factory()->create();
    runVideTrackImport($target, $file);
    expect(backupOf($target)['plays'])->toBe($file['plays']);
});

test('a backup keeps the order, outcomes and multiplicity of simultaneous attempts on repeat restores', function () {
    enableGamesModule();
    $owner = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $entry = ['user_id' => $owner->id, 'media_item_id' => $game->id, 'watched_at' => '2026-02-01 12:00:00', 'source' => 'ui'];
    Play::factory()->dropped()->create([...$entry, 'amount' => 30]);
    Play::factory()->count(2)->create([...$entry, 'amount' => 300, 'source' => 'api']);
    Play::factory()->onDay('2026-02-01')->create([...Arr::except($entry, 'watched_at'), 'amount' => 90]);
    projectLibrary($owner);

    $file = backupOf($owner);
    $target = User::factory()->create();
    runVideTrackImport($target, $file);
    expect(backupOf($target)['plays'])->toBe($file['plays']);
    expect(runVideTrackImport($target, $file)->summary)->toContain('plays: 0');
    expect(backupOf($target)['plays'])->toBe($file['plays']);
});

test('a backup leaves a locally edited counter and an earlier open attempt intact', function () {
    enableGamesModule();
    $target = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $entry = ['user_id' => $target->id, 'media_item_id' => $game->id];
    Play::factory()->create([...$entry, 'watched_at' => '2026-03-01 12:00:00', 'amount' => 90, 'source' => 'api']);
    MediaUserState::factory()->create([...$entry, 'status' => MediaUserStatus::OnHold, 'updated_at' => '2026-02-01', 'progress' => 15]);
    projectLibrary($target);
    $play = backupOf($target)['plays'][0];

    $run = runVideTrackImport($target, videTrackExportFile(['plays' => [
        [...$play, 'amount' => 30],
        [...$play, 'watched_at' => '2026-04-01T12:00:00Z'],
    ]]));
    expect($run->summary)->toContain('Different from yours, left as you have them – plays: 1')
        ->and($target->plays()->orderBy('id')->pluck('amount')->all())->toBe([90, 90])
        ->and($target->mediaStates()->sole()->progress)->toBe(15);
});

test('a backup carries an independent open attempt past its own history but respects a later local closure', function (PlayOutcome $outcome) {
    enableGamesModule();
    $owner = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $entry = ['user_id' => $owner->id, 'media_item_id' => $game->id];
    MediaUserState::factory()->create([...$entry, 'status' => MediaUserStatus::InProgress, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01', 'progress' => 120]);
    Play::factory()->create([...$entry, 'watched_at' => '2026-02-01', 'outcome' => $outcome, 'amount' => 300, 'source' => 'api']);
    projectLibrary($owner);
    $file = backupOf($owner);
    $target = User::factory()->create();
    runVideTrackImport($target, $file);
    runVideTrackImport($target, $file);
    expect(backupOf($target)['statuses'])->toBe($file['statuses'])
        ->and(backupOf($target)['plays'])->toBe($file['plays']);

    $local = User::factory()->create();
    Play::factory()->create([...$entry, 'user_id' => $local->id, 'watched_at' => '2026-03-01', 'outcome' => $outcome]);
    projectLibrary($local);
    runVideTrackImport($local, $file);
    expect($local->mediaStates()->exists())->toBeFalse();
})->with(PlayOutcome::cases());

test('a paused attempt at zero still resumes after a restore from an older file', function () {
    enableGamesModule();
    $game = MediaItem::factory()->game()->create();
    $target = User::factory()->create();
    $position = ['type' => $game->type, 'provider' => $game->provider, 'ref' => $game->provider_ref];
    runVideTrackImport($target, videTrackExportFile([
        'plays' => [[...$position, 'watched_at' => '2026-02-01', 'outcome' => 'completed', 'amount' => 0]],
        'statuses' => [[...$position, 'set_at' => '2026-03-01', 'status' => 'on_hold', 'progress' => 0]],
    ]));
    $state = $target->mediaStates()->sole();
    expect($state->progress)->toBe(0)
        ->and($state->updated_at)->toEqual($state->created_at)
        ->and($target->plays()->sole()->amount)->toBeNull();
    app(ResumeAttempt::class)->execute($target, $game);
    expect($target->mediaStates()->sole()->status)->toBe(MediaUserStatus::InProgress);
});

test('a backup moves an exact time between clocks and keeps a calendar day on its own date', function () {
    instanceTimezone('Asia/Tokyo');
    $owner = User::factory()->create();
    $entry = ['user_id' => $owner->id, 'media_item_id' => MediaItem::factory()->movie()->create()->id];
    Play::factory()->onDay('2026-07-12')->create($entry);
    Play::factory()->create([...$entry, 'watched_at' => '2026-07-12 12:00:00']);
    projectLibrary($owner);
    $file = backupOf($owner);

    instanceTimezone('America/New_York');
    $target = User::factory()->create();
    runVideTrackImport($target, $file);
    $plays = $target->plays()->get()->keyBy(fn (Play $play): string => $play->date_precision->value);
    expect($plays['day']->watched_at->toDateString())->toBe('2026-07-12')
        ->and($plays['exact']->watched_at->toIso8601String())->toBe('2026-07-11T23:00:00-04:00');
});

test('a pause still counts in the year it happened when the attempt began the year before', function () {
    enableGamesModule();
    $owner = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    MediaUserState::factory()->create([
        'user_id' => $owner->id, 'media_item_id' => $game->id, 'status' => MediaUserStatus::OnHold,
        'created_at' => '2025-03-20 14:00:00', 'updated_at' => '2026-03-20 14:00:00', 'progress' => 60,
    ]);
    projectLibrary($owner);
    $target = User::factory()->create();
    $file = backupOf($owner);
    runVideTrackImport($target, $file);
    $scope = app(UserHistory::class)->scope($target, StatisticsPeriod::ofYear(2026), 'game');
    expect(app(PeriodMarks::class)->of($target, $scope)[$game->id]['mark'] ?? null)->toBe(TitleMark::OnHold)
        ->and(backupOf($target)['statuses'])->toBe($file['statuses']);
});

test('a later exact match among simultaneous attempts is reserved before reporting a conflict', function () {
    enableGamesModule();
    $target = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    Play::factory()->create(['user_id' => $target->id, 'media_item_id' => $game->id, 'watched_at' => '2026-03-01', 'amount' => 90, 'source' => 'api']);
    projectLibrary($target);
    $play = backupOf($target)['plays'][0];
    $file = videTrackExportFile(['plays' => [
        [...$play, 'amount' => 30],
        $play,
        [...$play, 'amount' => 120, 'outcome' => 'dropped'],
    ]]);

    $first = runVideTrackImport($target, $file);
    $again = runVideTrackImport($target, $file);
    expect($target->plays()->orderBy('id')->pluck('amount')->all())->toBe([90, 30, 120])
        ->and($target->plays()->newestFirst()->firstOrFail()->outcome)->toBe(PlayOutcome::Dropped)
        ->and($first->summary)->not->toContain('Different from yours')
        ->and($again->summary)->not->toContain('Different from yours');
});

test('filling a paused counter from a backup keeps the year of the local pause', function () {
    enableGamesModule();
    $target = User::factory()->create();
    $game = MediaItem::factory()->game()->create();
    $state = MediaUserState::factory()->create([
        'user_id' => $target->id, 'media_item_id' => $game->id, 'status' => MediaUserStatus::OnHold,
        'created_at' => '2025-03-20', 'updated_at' => '2025-05-01', 'progress' => null,
    ]);
    projectLibrary($target);
    $file = backupOf($target);
    $file['statuses'][0]['progress'] = 0;
    runVideTrackImport($target, $file);
    expect($state->refresh()->progress)->toBe(0)
        ->and($state->updated_at->toDateString())->toBe('2025-05-01');
});

test('a backup keeps choices for disabled modules without exposing those modules on the settings page', function () {
    $choices = [
        'type_sources' => ['movie' => ['notifications' => []], 'game' => ['notifications' => ['followed']]],
        'mature_content' => ['tmdb' => 'adult', 'mal' => 'safe'],
        'calendar_game_platforms' => false,
        'notify_issues' => false,
    ];
    $owner = User::factory()->create(['preferences' => $choices]);
    $target = User::factory()->create();
    $file = backupOf($owner);
    $first = runVideTrackImport($target, $file);
    $again = runVideTrackImport($target, $file);

    expect($first->summary)->toContain('6 settings restored.', 'skipped for another reason: 0')
        ->and($again->summary)->not->toContain('settings restored.')
        ->and($target->refresh()->preferences->resolved())->toEqual($owner->preferences->resolved())
        ->and($target->preferences->toStored())->toEqual($choices)
        ->and(app(MediaTypeRegistry::class)->has('game'))->toBeFalse()
        ->and(app(MediaTypeRegistry::class)->has('comic'))->toBeFalse();

    $this->actingAs($target)->patch(route('settings.preferences.update'), $choices)
        ->assertSessionHasErrors(['type_sources', 'mature_content']);
    $this->actingAs($target)->patch(route('settings.preferences.update'), [
        'type_sources' => ['movie' => ['notifications' => ['backlog']]],
        'mature_content' => ['tmdb' => 'suggestive'],
    ])->assertSessionHasNoErrors();

    enableGamesModule();
    enableMangaModule();
    enableComicsModule();
    app()->forgetInstance(MediaTypeRegistry::class);
    app()->forgetInstance(ProviderRegistry::class);
    $choices = $target->refresh()->preferences;
    expect(app(MediaTypeRegistry::class)->has('game'))->toBeTrue()
        ->and(app(MediaTypeRegistry::class)->has('comic'))->toBeTrue()
        ->and($choices->notifies(NotificationEvent::Issues))->toBeFalse()
        ->and($choices->matrix(Surface::Notifications, 'game'))->toBe([TrackingSource::ManualFollow])
        ->and($choices->perPlatform(Surface::Calendar))->toBeFalse()
        ->and($choices->matureContent()->for('mal'))->toBe(MatureContent::Safe);
});

test('each backup preference is validated and counted per type or provider without overwriting local choices', function () {
    $target = User::factory()->create(['preferences' => [
        'type_sources' => ['game' => ['notifications' => ['backlog']]],
        'mature_content' => ['mal' => 'safe'],
    ]]);
    $run = runVideTrackImport($target, videTrackExportFile(['preferences' => [
        ['key' => 'type_sources', 'value' => [
            'game' => ['notifications' => []],
            'movie' => ['notifications' => ['followed']],
            'show' => ['calendar' => []],
            'unknown' => ['notifications' => []],
        ]],
        ['key' => 'mature_content', 'value' => ['mal' => 'adult', 'tmdb' => 'safe', 'unknown' => 'adult']],
    ]]));
    expect($run->summary)->toContain('Processed 7 entries.', '1 setting restored.', 'skipped for another reason: 4')
        ->and($run->errors)->toBe([
            'type_sources.show: a setting this instance does not take.',
            'type_sources.unknown: a setting this instance does not take.',
            'mature_content.tmdb: a setting this instance does not take.',
            'mature_content.unknown: a setting this instance does not take.',
        ])
        ->and($target->refresh()->preferences->toStored())->toEqual([
            'type_sources' => ['game' => ['notifications' => ['backlog']], 'movie' => ['notifications' => ['followed']]],
            'mature_content' => ['mal' => 'safe'],
        ]);
});

test('restoring manual follows and mutes twice respects the choices already on the account', function () {
    $owner = User::factory()->create();
    $target = User::factory()->create();
    $follow = app(SetFollow::class);
    $first = MediaItem::factory()->movie()->create();
    $second = MediaItem::factory()->movie()->create();
    $third = MediaItem::factory()->movie()->create();
    $follow->execute($owner, $first, FollowMode::Follow);
    $follow->execute($owner, $second, FollowMode::Mute);
    $follow->execute($owner, $third, FollowMode::Follow);
    $follow->execute($target, $third, FollowMode::Mute);

    $file = backupOf($owner);
    runVideTrackImport($target, $file);
    $again = runVideTrackImport($target, $file);
    expect($again->summary)->toContain('follows: 0', 'Different from yours, left as you have them – follows: 1')
        ->and($target->follows()->pluck('mode', 'media_item_id')->all())->toEqual([
            $first->id => FollowMode::Follow,
            $second->id => FollowMode::Mute,
            $third->id => FollowMode::Mute,
        ]);
});

test('blank choices cannot claim a disabled module setting ahead of a valid restore', function () {
    $target = User::factory()->create();
    $run = runVideTrackImport($target, videTrackExportFile(['preferences' => [
        ['key' => 'calendar_game_platforms', 'value' => ''],
        ['key' => 'mature_content', 'value' => ['mal' => '  ']],
        ['key' => 'type_sources', 'value' => [
            'game' => '',
            'comic' => [],
            'show' => ['notifications' => [' ']],
            'book' => ['notifications' => ''],
            'movie' => ['notifications' => []],
        ]],
        ['key' => 'timezone', 'value' => null],
    ]]));
    expect($run->summary)->toContain('1 setting restored.', 'skipped for another reason: 6')
        ->and($target->refresh()->preferences->toStored())->toBe(['type_sources' => ['movie' => ['notifications' => []]]]);

    $valid = runVideTrackImport($target, videTrackExportFile(['preferences' => [
        ['key' => 'calendar_game_platforms', 'value' => false],
        ['key' => 'mature_content', 'value' => ['mal' => 'safe']],
        ['key' => 'type_sources', 'value' => ['game' => ['notifications' => ['followed']]]],
    ]]));
    expect($valid->summary)->toContain('3 settings restored.');
});

test('a second export preserves attempts, cycles, a zero counter and preferences after two restores', function () {
    enableGamesModule();
    $owner = User::factory()->create(['preferences' => ['timezone' => 'Pacific/Kiritimati', 'reading_pace_pages' => 40]]);
    $target = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01']]);
    $movie = MediaItem::factory()->movie()->create();
    $game = MediaItem::factory()->game()->create();
    $when = WatchedAt::at(CarbonImmutable::parse('2025-12-31 12:00:00'));
    app(MarkWatched::class)->execute($owner, $show, $when);
    app(StartRewatch::class)->execute($owner, $show);
    app(MarkWatched::class)->execute($owner, $show, $when);
    app(MarkWatched::class)->execute($owner, $movie, $when);
    app(MarkWatched::class)->execute($owner, $movie, $when);
    app(LogProgress::class)->execute($owner, $game, null, 0);
    $export = backupOf($owner);
    expect($export['plays'])->toHaveCount(4)
        ->and($export['statuses'][0]['progress'])->toBe(0);
    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(runVideTrackImport($target, $export)->status)->toBe(TaskRunStatus::Success);
        Storage::disk('local')->assertMissing('imports/test.json');
        // Only the account name and the time of writing belong to the new export.
        $header = ['username', 'exported_at'];
        expect(Arr::except(backupOf($target->refresh()), $header))->toBe(Arr::except($export, $header));
    }
});
