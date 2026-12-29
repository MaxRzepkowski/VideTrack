<?php

use App\Actions\Library\ClearUserData;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\UnmarkWatched;
use App\Actions\Media\BuildWatchStats;
use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Enums\PositionStatus;
use App\Enums\TaskRunStatus;
use App\Library\Events\IssueReadsRestored;
use App\Library\IssueReadings;
use App\Library\LibraryProjector;
use App\Library\LibraryStates;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\TaskRun;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** @param array<string, mixed> $sections */
function restoreComicBackup(User $user, array $sections): TaskRun
{
    Storage::fake('local');
    Storage::disk('local')->put('imports/comics.json', json_encode([
        'format' => 'videtrack-export',
        'version' => 1,
        ...$sections,
    ], JSON_THROW_ON_ERROR));

    return runImportFile($user, 'videtrack', 'imports/comics.json');
}

beforeEach(function () {
    enableComicsModule();
    Http::fake([
        '*/volume/4050-42/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'name' => 'The Signal', 'count_of_issues' => 4,
            'issues' => [
                ['id' => 201, 'issue_number' => '500A'],
                ['id' => 93, 'issue_number' => '0'],
                ['id' => 77, 'issue_number' => '1'],
                ['id' => 200, 'issue_number' => '500'],
            ],
        ]]),
    ]);
});

test('a comic backup resolves the series index once, including skips, repeat reads, a drop and an empty cycle', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $issue = ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:200', 'source_id' => '200'];
    $read = [...$issue, 'outcome' => 'completed', 'watched_at' => '2025-03-01T10:00:00+00:00'];
    $file = [
        'cycles' => [
            [...$series, 'number' => 2, 'started_at' => '2025-04-01T10:00:00+00:00'],
            [...$series, 'number' => 3, 'started_at' => '2025-05-01T10:00:00+00:00'],
        ],
        'plays' => [
            $read, $read,
            [...$read, 'ref' => '42:93', 'source_id' => '93', 'outcome' => 'dropped'],
            [...$read, 'cycle' => 2],
            [...$series, 'outcome' => 'dropped', 'watched_at' => '2025-04-02T10:00:00+00:00', 'cycle' => 2],
        ],
        'ratings' => [[...$issue, 'rating' => 9]],
        'favorites' => [[...$issue, 'favorited_at' => '2025-03-01T10:01:00+00:00']],
        'lists' => [['title' => 'Selected stories', 'items' => [$issue, $series]]],
    ];

    expect(restoreComicBackup($reader, $file)->status)->toBe(TaskRunStatus::Success);
    $copy = backupOf($reader);
    $current = app(LibraryStates::class)->resolveItem($reader, MediaItem::query()->where('type', 'comic')->firstOrFail());
    expect(array_column($copy['cycles'], 'number'))->toBe([2, 3])
        ->and($current->cycle)->toBe(3)
        ->and($current->watchedEpisodes)->toBe(0)
        ->and($current->skippedEpisodes)->toBe(0)
        ->and($current->nextEpisode?->ref)->toBe('42:93')
        ->and(array_column($copy['plays'], 'ref'))->toBe(['42:200', '42:200', '42:93', '42:200', '42'])
        ->and(array_column($copy['plays'], 'outcome'))->toBe(['completed', 'completed', 'dropped', 'completed', 'dropped'])
        ->and(array_column($copy['plays'], 'cycle'))->toBe([2, 2])
        ->and(array_column($copy['ratings'], 'ref'))->toBe(['42:200'])
        ->and(array_column($copy['favorites'], 'ref'))->toBe(['42:200'])
        ->and(array_column(collect($copy['lists'])->firstWhere('title', 'Selected stories')['items'], 'ref'))->toBe(['42:200', '42'])
        ->and(MediaItem::query()->where('provider_ref', '42:200')->firstOrFail()->number)->toBe(3);

    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    restoreComicBackup($other, $copy);
    $again = backupOf($other);
    expect($again['cycles'])->toBe($copy['cycles'])
        ->and($again['plays'])->toBe($copy['plays'])
        ->and($again['favorites'])->toBe($copy['favorites'])
        ->and($again['lists'])->toBe($copy['lists'])
        ->and($again['ratings'])->toBe($copy['ratings']);
    Http::assertSentCount(1);
});

test('a pre-issue backup preserves the open counter and independent closed history without inventing reading dates', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $file = [
        'plays' => [
            [...$series, 'outcome' => 'completed', 'amount' => 7, 'watched_at' => '2025-03-01T10:00:00+00:00'],
            [...$series, 'outcome' => 'dropped', 'amount' => 3, 'watched_at' => '2025-04-01T10:00:00+00:00'],
        ],
        'statuses' => [[...$series, 'status' => 'on_hold', 'progress' => 2, 'set_at' => '2025-05-01T10:00:00+00:00']],
    ];
    restoreComicBackup($reader, $file);
    restoreComicBackup($reader, $file);
    $copy = backupOf($reader);
    expect(array_column($copy['plays'], 'amount'))->toBe([7, 3])
        ->and(array_column($copy['plays'], 'type'))->toBe(['comic', 'comic'])
        ->and(array_column($copy['plays'], 'undated_issue_refs'))->toBe([[], []])
        ->and($copy['plays'][1]['prior_attempt'])->toBeTrue()
        ->and(array_column($copy['statuses'], 'status'))->toBe(['on_hold'])
        ->and(array_column($copy['statuses'], 'progress'))->toBe([null])
        ->and(array_column($copy['undated_issue_reads'], 'source_id'))->toEqualCanonicalizing(['93', '77'])
        ->and($reader->mediaStates()->sole()->progress)->toBe(2);
});

test('undated reads survive new local ids, ties in closed history, a cleared mapping and a repeat restore', function () {
    $reader = User::factory()->create();
    $attempt = [
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'outcome' => 'completed', 'amount' => 3, 'watched_at' => '2025-03-01T10:00:00+00:00',
    ];
    $file = [
        'plays' => [
            [...$attempt, 'undated_issue_refs' => []],
            [...$attempt, 'undated_issue_refs' => ['42:200', '42:93']],
            $attempt,
        ],
        'undated_issue_reads' => [
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:201'],
        ],
    ];

    $first = restoreComicBackup($reader, $file);
    expect($first->status)->toBe(TaskRunStatus::Success)
        ->and($first->summary)->toContain('3 issues restored without a reading date.');
    $copy = backupOf($reader);
    // The latest counter covers 93, 77 and 200. Only 77 has no other owner.
    expect(array_column($copy['plays'], 'undated_issue_refs'))->toBe([[], ['42:200', '42:93'], ['42:77']])
        ->and(array_column($copy['undated_issue_reads'], 'ref'))->toBe(['42:201'])
        ->and($copy['undated_issue_reads'][0])->not->toHaveKeys(['media_item_id', 'play_id', 'watched_at']);
    $old = MediaItem::query()->where('type', 'issue')->pluck('id');
    MediaItem::query()->where('type', 'comic')->delete();
    $other = User::factory()->create();
    Event::fake([IssueReadsRestored::class]);
    restoreComicBackup($other, $copy);
    restoreComicBackup($other, $copy);
    $again = backupOf($other);
    expect($again['plays'])->toBe($copy['plays'])
        ->and($again['undated_issue_reads'])->toBe($copy['undated_issue_reads'])
        ->and($other->plays()->count())->toBe(3)
        ->and(DB::table('undated_issue_reads')->where('user_id', $other->id)->whereNotIn('media_item_id', $old)->count())->toBe(4)
        ->and(backupOf(User::factory()->create())['undated_issue_reads'])->toBe([]);
    Event::assertDispatchedTimes(IssueReadsRestored::class, 4);
    Http::assertSentCount(1);
});

test('an absent or mismatched issue is reported without substituting a printed number or touching another series', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $file = [
        'plays' => [
            [...$series, 'outcome' => 'dropped', 'amount' => 3, 'watched_at' => '2025-03-01T10:00:00+00:00', 'undated_issue_refs' => ['42:93', '42:500', '77:200']],
        ],
        'undated_issue_reads' => [
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:77', 'source_id' => '93'],
            $series,
        ],
    ];

    $run = restoreComicBackup($reader, $file);
    $copy = backupOf($reader);
    expect($run->errors)->not->toBeEmpty()
        ->and($copy['plays'][0]['undated_issue_refs'])->toBe(['42:93'])
        ->and($copy['plays'][0]['pending_issue_refs'])->toBe(['42:500'])
        ->and($copy['undated_issue_reads'])->toBe([]);
    Http::assertSentCount(1);
});

test('a dated reread and a skip leave the same first gap after a restore and a projection rebuild', function () {
    $reader = User::factory()->create();
    $issue = ['provider' => 'comicvine', 'type' => 'issue'];
    $read = [...$issue, 'ref' => '42:200', 'outcome' => 'completed', 'watched_at' => '2025-03-01T10:00:00+00:00'];
    restoreComicBackup($reader, [
        'undated_issue_reads' => [[...$issue, 'ref' => '42:93'], [...$issue, 'ref' => '42:200']],
        'plays' => [$read, [...$read, 'ref' => '42:77', 'outcome' => 'dropped']],
    ]);

    $series = MediaItem::query()->where('type', 'comic')->firstOrFail();
    $first = MediaItem::query()->where('provider_ref', '42:93')->firstOrFail();
    $states = app(LibraryStates::class);
    $current = $states->resolveItem($reader, $series);
    expect($current->watchedEpisodes)->toBe(2)
        ->and($current->skippedEpisodes)->toBe(1)
        ->and($current->nextEpisode?->ref)->toBe('42:201')
        ->and($states->resolveItem($reader, $first)->watched)->toBeTrue()
        ->and($reader->plays()->count())->toBe(2);
    app(LibraryProjector::class)->rebuild($reader);
    expect($states->resolveItem($reader, $series))->toEqual($current)
        ->and($states->resolveItem($reader, $first)->watched)->toBeTrue();
});

test('a mapped 716-issue reading restores without one detail request per issue', function () {
    $reader = User::factory()->create();
    $ids = range(1, 716);
    Http::fake([
        '*/volume/4050-43/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 43, 'name' => 'A long story', 'count_of_issues' => count($ids),
            'issues' => array_map(fn (int $id) => ['id' => $id, 'issue_number' => (string) $id], $ids),
        ]]),
    ]);
    $read = [
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '43',
        'outcome' => 'completed', 'amount' => count($ids), 'watched_at' => '2025-03-01T10:00:00+00:00',
        'undated_issue_refs' => array_map(fn (int $id) => '43:'.$id, $ids),
    ];
    restoreComicBackup($reader, ['plays' => [$read]]);
    $series = MediaItem::query()->where('type', 'comic')->firstOrFail();
    $state = app(LibraryStates::class)->resolveItem($reader, $series);
    expect($reader->plays()->count())->toBe(1)
        ->and($state->watchedEpisodes)->toBe(716)
        ->and($state->watched)->toBeTrue()
        ->and(backupOf($reader)['plays'][0]['undated_issue_refs'])->toHaveCount(716);
    Http::assertSentCount(1);
});

test('a malformed mapping never turns into the first N issues or a read in another cycle', function () {
    $reader = User::factory()->create();
    $read = [
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'outcome' => 'completed', 'amount' => 3, 'watched_at' => '2025-03-01T10:00:00+00:00',
    ];
    $run = restoreComicBackup($reader, [
        'plays' => [
            [...$read, 'undated_issue_refs' => null],
            [...$read, 'undated_issue_refs' => ['42:93', ['ref' => '42:77']]],
            [...$read, 'undated_issue_refs' => ['42:93'], 'cycle' => 2],
            [...$read, 'undated_issue_refs' => ['42:93'], 'cycle' => 0],
            [...$read, 'undated_issue_refs' => ['87:93']],
            [...$read, 'undated_issue_refs' => ['missing']],
            [...$read, 'undated_issue_refs' => [], 'pending_issue_refs' => null],
            [...$read, 'pending_issue_refs' => ['42:93']],
            [...$read, 'undated_issue_refs' => ['42:77'], 'pending_issue_refs' => [93]],
            [...$read, 'undated_issue_refs' => [], 'prior_attempt' => true],
            [...$read, 'outcome' => 'dropped', 'prior_attempt' => true],
            [...$read, 'outcome' => 'dropped', 'prior_attempt' => 'yes', 'undated_issue_refs' => []],
            [...$read, 'outcome' => 'dropped', 'prior_attempt' => true, 'undated_issue_refs' => [], 'cycle' => 2],
            [...$read, 'outcome' => 'dropped', 'prior_attempt' => true, 'undated_issue_refs' => ['42:77']],
            [...$read, 'outcome' => 'dropped', 'prior_attempt' => true, 'undated_issue_refs' => [], 'pending_issue_refs' => ['42:77']],
            [...$read, 'type' => 'issue', 'ref' => '42:200', 'undated_issue_refs' => []],
            [...$read, 'type' => 'issue', 'ref' => '42:201'],
        ],
        'undated_issue_reads' => [
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:93', 'cycle' => 2],
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:93', 'source_id' => 77],
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:200', 'source_id' => []],
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:77', 'play_id' => 123, 'user_id' => 999],
        ],
    ]);

    $copy = backupOf($reader);
    expect($run->errors)->not->toBeEmpty()
        ->and(array_column($copy['plays'], 'ref'))->toBe(['42:201'])
        ->and($copy['cycles'])->toBe([])
        ->and(array_column($copy['undated_issue_reads'], 'ref'))->toBe(['42:77'])
        ->and(DB::table('undated_issue_reads')->where('user_id', $reader->id)->sole()->play_id)->toBeNull();
    Http::assertSentCount(1);
});

test('an older backup does not resurrect issues deliberately cleared from a local attempt', function () {
    $reader = User::factory()->create();
    $read = [
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'outcome' => 'completed', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00',
    ];
    restoreComicBackup($reader, ['plays' => [[...$read, 'undated_issue_refs' => []]]]);
    restoreComicBackup($reader, ['plays' => [[...$read, 'undated_issue_refs' => ['42:93', '42:77']]]]);

    expect(array_column(backupOf($reader)['plays'], 'undated_issue_refs'))->toBe([[]])
        ->and(DB::table('undated_issue_reads')->where('user_id', $reader->id)->count())->toBe(0);
});

test('one failed lookup of a legacy volume leaves the mapping available for a later retry', function () {
    $reader = User::factory()->create();
    MediaItem::factory()->comic()->create(['provider_ref' => '44', 'metadata' => ['issues' => 3]]);
    Http::fake([
        '*/volume/4050-44/*' => Http::sequence()
            ->push(['status_code' => 102])
            ->push(['status_code' => 1, 'results' => [
                'id' => 44, 'name' => 'A recovered volume', 'count_of_issues' => 3,
                'issues' => [
                    ['id' => 93, 'issue_number' => '0'],
                    ['id' => 77, 'issue_number' => '1'],
                    ['id' => 200, 'issue_number' => '500'],
                ],
            ]]),
    ]);
    $file = [
        'plays' => [[
            'provider' => 'comicvine', 'type' => 'comic', 'ref' => '44',
            'outcome' => 'completed', 'amount' => 1, 'watched_at' => '2025-03-01T10:00:00+00:00',
            'undated_issue_refs' => ['44:200'],
        ]],
        'undated_issue_reads' => [
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '44:93'],
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '44:77'],
        ],
    ];
    $failed = restoreComicBackup($reader, $file);
    expect($failed->errors)->not->toBeEmpty()
        ->and($reader->plays()->count())->toBe(0)
        ->and(backupOf($reader)['undated_issue_reads'])->toBe([]);
    Http::assertSentCount(1);
    restoreComicBackup($reader, $file);
    $copy = backupOf($reader);
    expect($copy['plays'][0]['undated_issue_refs'])->toBe(['44:200'])
        ->and($copy['undated_issue_reads'])->toHaveCount(2);
    Http::assertSentCount(2);
});

test('a single index and one page of dates recover missing ids without offering a future issue', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '45', 'metadata' => ['issues' => 1]]);
    app(IssueCatalog::class)->refresh($series, [new IssueEntry('77', '1', 'A known issue', 0)]);
    $later = today()->addDay()->toDateString();
    Http::fake([
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 93, 'volume' => ['id' => 45], 'store_date' => '2025-01-03'],
            ['id' => 200, 'volume' => ['id' => 45], 'store_date' => '2025-01-04'],
            ['id' => 201, 'volume' => ['id' => 45], 'store_date' => $later],
        ]]),
        '*/volume/4050-45/*' => Http::sequence()
            ->push(['status_code' => 102])
            ->push(['status_code' => 1, 'results' => [
                'id' => 45, 'name' => 'A recovered volume', 'count_of_issues' => 4,
                'issues' => [
                    ['id' => 77, 'issue_number' => '1'],
                    ['id' => 93, 'issue_number' => '2'],
                    ['id' => 200, 'issue_number' => '3'],
                    ['id' => 201, 'issue_number' => '4'],
                ],
            ]]),
    ]);
    $file = [
        'plays' => [[
            'provider' => 'comicvine', 'type' => 'comic', 'ref' => '45',
            'outcome' => 'completed', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00',
            'undated_issue_refs' => ['45:93', '45:77'],
        ]],
        'favorites' => [
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '45:200'],
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '45:77'],
        ],
    ];
    $failed = restoreComicBackup($reader, $file);
    $partial = backupOf($reader);
    expect($failed->errors)->not->toBeEmpty()
        ->and($partial['plays'][0]['undated_issue_refs'])->toBe(['45:77'])
        ->and($partial['plays'][0]['pending_issue_refs'])->toBe(['45:93'])
        ->and(array_column($partial['favorites'], 'ref'))->toBe(['45:77']);
    Http::assertSentCount(1);

    $recovered = restoreComicBackup($reader, $file);
    $full = backupOf($reader);
    $current = app(LibraryStates::class)->resolveItem($reader, $series->refresh());
    expect($recovered->errors)->toBeEmpty()
        ->and($recovered->summary)->toContain('1 issue restored without a reading date.')
        ->and($full['plays'])->toHaveCount(1)
        ->and($full['plays'][0]['undated_issue_refs'])->toBe(['45:77', '45:93'])
        ->and($current->watchedEpisodes)->toBe(2)
        ->and($current->airedEpisodes)->toBe(3)
        ->and($series->children()->where('source_id', '201')->sole()->release_date->toDateString())->toBe($later)
        ->and($current->nextEpisode?->ref)->toBe('45:200')
        ->and(array_column($full['favorites'], 'ref'))->toEqualCanonicalizing(['45:77', '45:200']);
    Http::assertSentCount(3);
    restoreComicBackup($reader, $file);
    Http::assertSentCount(3);
});

test('a later import can fill an unavailable issue without undoing a local correction', function (bool $corrected) {
    $reader = User::factory()->create();
    $file = ['plays' => [[
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'outcome' => 'completed', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00',
        'undated_issue_refs' => ['42:93', '42:500', '42:500'],
    ]]];
    $first = restoreComicBackup($reader, $file);
    expect($first->errors)->not->toBeEmpty()
        ->and(backupOf($reader)['plays'][0]['undated_issue_refs'])->toBe(['42:93']);
    $series = MediaItem::query()->where('type', 'comic')->sole();
    if ($corrected) {
        $this->actingAs($reader)->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:93']))->assertOk();
    }

    $partial = backupOf($reader);
    $other = User::factory()->create();
    restoreComicBackup($other, $partial);
    expect($partial['plays'][0]['pending_issue_refs'])->toBe(['42:500'])
        ->and(backupOf($other)['plays'])->toBe($partial['plays']);

    $catalog = app(IssueCatalog::class);
    $index = $catalog->index($series);
    $index[] = new IssueEntry('500', '501', 'Back in print', 4);
    $series->update(['metadata' => ['issues' => count($index)]]);
    $catalog->refresh($series, $index);
    $second = restoreComicBackup($reader, $file);
    $expected = $corrected ? ['42:500'] : ['42:500', '42:93'];
    $copy = backupOf($reader);
    expect($second->errors)->toBeEmpty()
        ->and($reader->plays()->count())->toBe(1)
        ->and($copy['plays'][0]['undated_issue_refs'])->toBe($expected)
        ->and($copy['plays'][0])->not->toHaveKey('pending_issue_refs')
        ->and(backupOf($other)['plays'])->toBe($partial['plays']);

    restoreComicBackup($other, $partial);
    restoreComicBackup($other, $file);
    expect(backupOf($other)['plays'])->toBe($copy['plays'])
        ->and(backupOf($reader)['plays'])->toBe($copy['plays']);
})->with([false, true]);

test('a disabled comics module skips a backup without issuing provider requests or touching local history', function () {
    config(['tracker.comicvine.api_key' => null]);
    $reader = User::factory()->create();
    $file = [
        'plays' => [[
            'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
            'outcome' => 'completed', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00',
            'undated_issue_refs' => ['42:93'], 'pending_issue_refs' => ['42:500'],
        ]],
        'undated_issue_reads' => [['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:77']],
    ];
    $run = restoreComicBackup($reader, $file);

    expect($run->errors)->toHaveCount(2)
        ->and(backupOf($reader)['plays'])->toBe([])
        ->and(backupOf($reader)['undated_issue_reads'])->toBe([])
        ->and(MediaItem::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('a prior drop and a mapped completion cannot become the current attempt after a backup round trip', function (bool $onHold) {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $file = [
        'plays' => [
            [...$series, 'outcome' => 'completed', 'amount' => 4, 'watched_at' => '2025-04-01T10:00:00+00:00', 'undated_issue_refs' => []],
            [...$series, 'outcome' => 'dropped', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00', 'undated_issue_refs' => [], 'prior_attempt' => true],
            ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:200', 'outcome' => 'completed', 'watched_at' => '2025-02-01T10:00:00+00:00'],
        ],
    ];
    if ($onHold) {
        $file['statuses'] = [[...$series, 'status' => 'on_hold', 'set_at' => '2025-05-01T10:00:00+00:00']];
    }
    restoreComicBackup($reader, $file);
    $copy = backupOf($reader);
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    restoreComicBackup($other, $file);
    $current = app(LibraryStates::class)->resolveItem($other, MediaItem::query()->where('type', 'comic')->sole());
    expect($copy['plays'][1]['prior_attempt'])->toBeTrue()
        ->and($copy['plays'][1]['undated_issue_refs'])->toBe([])
        ->and(array_column($copy['plays'], 'amount'))->toBe([null, 2, 4])
        ->and(backupOf($other)['plays'])->toBe($copy['plays'])
        ->and($current->status)->toBe($onHold ? PositionStatus::OnHold : null)
        ->and($current->watchedEpisodes)->toBe(1)
        ->and($current->nextEpisode?->ref)->toBe('42:93')
        ->and(app(BuildWatchStats::class)->execute($other)['comic']->amount)->toBe(7);
})->with([false, true]);

test('out-of-order legacy attempts keep their amounts even when the last count exceeds the index', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $file = ['plays' => [
        [...$series, 'outcome' => 'completed', 'amount' => 7, 'watched_at' => '2025-04-01T10:00:00+00:00'],
        [...$series, 'outcome' => 'dropped', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00'],
    ]];
    restoreComicBackup($reader, $file);
    restoreComicBackup($reader, $file);
    $item = MediaItem::query()->where('type', 'comic')->sole();
    $copy = backupOf($reader);
    $current = app(LibraryStates::class)->resolveItem($reader, $item);
    expect(array_column($copy['plays'], 'amount'))->toBe([2, 7])
        ->and(array_column($copy['plays'], 'undated_issue_refs'))->toBe([])
        ->and($copy['undated_issue_reads'])->toBe([])
        ->and(app(BuildWatchStats::class)->execute($reader)['comic']->amount)->toBe(9)
        ->and($current->status)->not->toBe(PositionStatus::Dropped);
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    $this->actingAs($other)->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:93']))->assertServiceUnavailable();
    expect(backupOf($other)['plays'])->toBe($copy['plays']);
});

test('a correction after a legacy drop and later completion persists as a separate attempt in the next backup', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $file = ['plays' => [
        [...$series, 'outcome' => 'completed', 'amount' => 4, 'watched_at' => '2025-04-01T10:00:00+00:00'],
        [...$series, 'outcome' => 'dropped', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00'],
    ]];
    restoreComicBackup($reader, $file);
    $this->actingAs($reader)->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:93']))->assertOk();
    $copy = backupOf($reader);
    expect($copy['plays'][0]['prior_attempt'])->toBeTrue()
        ->and(array_column($copy['plays'], 'amount'))->toBe([2, 4])
        ->and(array_column($copy['plays'], 'undated_issue_refs'))->toBe([[], ['42:200', '42:201', '42:77']]);

    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    restoreComicBackup($other, $file);
    $current = app(LibraryStates::class)->resolveItem($other, MediaItem::query()->where('type', 'comic')->sole());
    expect(backupOf($other)['plays'])->toBe($copy['plays'])
        ->and($current->status)->not->toBe(PositionStatus::Dropped)
        ->and($current->watchedEpisodes)->toBe(3)
        ->and($current->nextEpisode?->ref)->toBe('42:93');
});

test('importing an old pause again preserves a correction to individual issues', function (bool $clearAll) {
    $reader = User::factory()->create();
    $this->actingAs($reader);
    $file = ['statuses' => [[
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'status' => 'on_hold', 'progress' => 2, 'set_at' => '2025-05-01T10:00:00+00:00',
    ]]];
    restoreComicBackup($reader, $file);
    $series = MediaItem::query()->where('type', 'comic')->sole();
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:93']))->assertOk()
        ->assertJsonPath('states.comic:42.watchedEpisodes', 1);
    if ($clearAll) {
        $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:77']))->assertOk();
    }

    $expected = $clearAll ? 0 : 1;
    $stats = app(BuildWatchStats::class);
    $before = $stats->execute($reader)['comic']->amount ?? 0;
    $restored = restoreComicBackup($reader, $file);
    $after = $stats->execute($reader)['comic']->amount ?? 0;
    $read = app(LibraryStates::class)->resolveItem($reader, $series)->watchedEpisodes;
    $copy = backupOf($reader);
    expect([$before, $read, $after])->toBe([$expected, $expected, $expected])
        ->and($restored->summary)->toContain('Different from yours')
        ->and($copy['statuses'][0]['progress'])->toBeNull()
        ->and($copy['undated_issue_reads'])->toHaveCount($expected);
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    restoreComicBackup($other, $file);
    expect(backupOf($other)['statuses'])->toBe($copy['statuses'])
        ->and(backupOf($other)['undated_issue_reads'])->toBe($copy['undated_issue_reads']);
})->with([false, true]);

test('an individual restore preserves an existing paused counter before merging reads and exporting again', function (string $section, string $ref, int $count) {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $pause = ['statuses' => [[...$series, 'status' => 'on_hold', 'progress' => 3, 'set_at' => '2025-01-01T10:00:00+00:00']]];
    restoreComicBackup($reader, $pause);
    $position = ['provider' => 'comicvine', 'type' => 'issue', 'ref' => $ref];
    $file = [$section => [$section === 'plays'
        ? [...$position, 'outcome' => 'completed', 'watched_at' => '2025-01-02T10:00:00+00:00']
        : $position]];
    restoreComicBackup($reader, $file);
    restoreComicBackup($reader, $file);
    $copy = backupOf($reader);
    $item = MediaItem::query()->where('type', 'comic')->sole();
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    foreach ([$reader, $other] as $user) {
        $state = app(LibraryStates::class)->resolveItem($user, $item);
        expect($state->status)->toBe(PositionStatus::OnHold)
            ->and($state->watchedEpisodes)->toBe($count)
            ->and(backupOf($user)['statuses'][0]['progress'])->toBeNull()
            ->and(backupOf($user)['statuses'][0]['set_at'])->toBe($pause['statuses'][0]['set_at'])
            ->and(backupOf($user)['undated_issue_reads'])->toHaveCount($section === 'plays' ? 3 : $count)
            ->and(app(BuildWatchStats::class)->execute($user)['comic']->amount)->toBe($section === 'plays' ? 4 : $count);
    }
    Http::assertSentCount(1);
})->with([
    'one overlapping issue' => ['undated_issue_reads', '42:77', 3],
    'one more issue' => ['undated_issue_reads', '42:201', 4],
    'one dated reread' => ['plays', '42:77', 3],
    'one more dated issue' => ['plays', '42:201', 4],
]);

test('new undated issues keep local closed history linked without assigning a new reading date', function (string $outcome) {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    restoreComicBackup($reader, ['plays' => [[...$series, 'outcome' => $outcome, 'amount' => 2, 'watched_at' => '2025-01-01T10:00:00+00:00']]]);
    restoreComicBackup($reader, ['undated_issue_reads' => [['type' => 'issue', 'provider' => 'comicvine', 'ref' => '42:201']]]);
    $copy = backupOf($reader);
    $state = app(LibraryStates::class)->resolveItem($reader, MediaItem::query()->where('type', 'comic')->sole());
    expect($copy['plays'])->toHaveCount(1)
        ->and($copy['plays'][0]['undated_issue_refs'])->toBe(['42:77', '42:93'])
        ->and(array_column($copy['undated_issue_reads'], 'ref'))->toBe(['42:201'])
        ->and($state->watchedEpisodes)->toBe(3)
        ->and($state->status)->toBe($outcome === 'dropped' ? PositionStatus::Dropped : null)
        ->and(app(BuildWatchStats::class)->execute($reader)['comic']->amount)->toBe(3);
})->with(['dropped', 'completed']);

test('an incomplete issue index refuses an individual restore without losing a larger local count', function () {
    $reader = User::factory()->create();
    restoreComicBackup($reader, ['statuses' => [[
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42', 'status' => 'on_hold', 'progress' => 7, 'set_at' => '2025-01-01T10:00:00+00:00',
    ]]]);
    $before = backupOf($reader);
    $position = ['type' => 'issue', 'provider' => 'comicvine', 'ref' => '42:77'];
    $run = restoreComicBackup($reader, [
        'undated_issue_reads' => [$position],
        'plays' => [[...$position, 'outcome' => 'completed', 'watched_at' => '2025-02-01T10:00:00+00:00']],
        'ratings' => [[...$position, 'rating' => 8]],
    ]);
    $after = backupOf($reader);
    expect($run->errors)->not->toBeEmpty()
        ->and($after['statuses'])->toBe($before['statuses'])
        ->and($after['undated_issue_reads'])->toBe([])
        ->and($after['plays'])->toBe([])
        ->and($after['ratings'][0]['rating'])->toBe(8);
});

test('a backup cannot undo an explicit resume of the same series drop on this account', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    restoreComicBackup($reader, ['plays' => [
        ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:93', 'outcome' => 'completed', 'watched_at' => '2024-01-02T12:00:00+00:00'],
        [...$series, 'outcome' => 'dropped', 'watched_at' => '2024-01-03T12:00:00+00:00'],
    ]]);
    $copy = backupOf($reader);
    $this->actingAs($reader)->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null])->assertOk();
    $run = restoreComicBackup($reader, $copy);
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    $item = MediaItem::query()->where('type', 'comic')->sole();
    $states = app(LibraryStates::class);
    expect($states->resolveItem($reader, $item)->status)->not->toBe(PositionStatus::Dropped)
        ->and(array_column(backupOf($reader)['plays'], 'ref'))->toBe(['42:93'])
        ->and($run->summary)->toContain('Different from yours')
        ->and($states->resolveItem($other, $item)->status)->toBe(PositionStatus::Dropped);
});

test('an imported cycle protects a paused first reading and opens the new cycle at zero', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    restoreComicBackup($reader, ['statuses' => [[...$series, 'status' => 'on_hold', 'progress' => 3, 'set_at' => '2025-01-01T10:00:00+00:00']]]);
    restoreComicBackup($reader, ['cycles' => [[...$series, 'number' => 2, 'started_at' => '2025-03-01T10:00:00+00:00']]]);
    $copy = backupOf($reader);
    $state = app(LibraryStates::class)->resolveItem($reader, MediaItem::query()->where('type', 'comic')->sole());
    expect($copy['undated_issue_reads'])->toHaveCount(3)
        ->and($copy['statuses'][0]['progress'])->toBeNull()
        ->and($copy['statuses'][0]['status'])->toBe('on_hold')
        ->and($state->cycle)->toBe(2)
        ->and($state->watchedEpisodes)->toBe(0);
});

test('resuming a second cycle leaves a backup free to restore a separate drop at the same moment in cycle one', function () {
    $reader = User::factory()->create();
    $series = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $drop = [...$series, 'outcome' => 'dropped', 'watched_at' => '2024-01-03T12:00:00+00:00'];
    $file = [
        'cycles' => [[...$series, 'number' => 2, 'started_at' => '2024-01-01T10:00:00+00:00']],
        'plays' => [[...$drop, 'cycle' => 2]],
    ];
    restoreComicBackup($reader, $file);
    $this->actingAs($reader)->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null])->assertOk();
    $file['plays'][] = $drop;
    restoreComicBackup($reader, $file);
    restoreComicBackup($reader, $file);
    $state = app(LibraryStates::class)->resolveItem($reader, MediaItem::query()->where('type', 'comic')->sole());
    expect($reader->plays()->sole()->watch_cycle_id)->toBeNull()
        ->and($state->cycle)->toBe(2)
        ->and($state->status)->not->toBe(PositionStatus::Dropped);
});

test('an empty cycle restores over a volume with no local index only when its original reading is safe', function () {
    $reader = User::factory()->create();
    MediaItem::factory()->comic()->create(['provider_ref' => '46', 'metadata' => ['issues' => 3]]);
    $position = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '46'];
    restoreComicBackup($reader, ['statuses' => [[...$position, 'status' => 'on_hold', 'progress' => 2, 'set_at' => '2025-01-01T10:00:00+00:00']]]);
    Http::fake([
        '*/volume/4050-46/*' => Http::sequence()
            ->push(['status_code' => 102])
            ->push(['status_code' => 1, 'results' => [
                'id' => 46, 'name' => 'A recovered volume', 'count_of_issues' => 3,
                'issues' => [
                    ['id' => 93, 'issue_number' => '0'],
                    ['id' => 77, 'issue_number' => '1'],
                    ['id' => 200, 'issue_number' => '500'],
                ],
            ]]),
    ]);
    $file = ['cycles' => [[...$position, 'number' => 2, 'started_at' => '2025-03-01T10:00:00+00:00']]];
    $before = backupOf($reader);
    $first = restoreComicBackup($reader, $file);
    expect($first->errors)->not->toBeEmpty()
        ->and(backupOf($reader)['cycles'])->toBe([])
        ->and(backupOf($reader)['statuses'])->toBe($before['statuses']);
    Http::assertSentCount(1);

    $second = restoreComicBackup($reader, $file);
    $copy = backupOf($reader);
    expect($second->errors)->toBeEmpty()
        ->and(array_column($copy['cycles'], 'number'))->toBe([2])
        ->and(array_column($copy['undated_issue_reads'], 'ref'))->toEqualCanonicalizing(['46:77', '46:93'])
        ->and($copy['statuses'][0]['status'])->toBe('on_hold')
        ->and($copy['statuses'][0]['progress'])->toBeNull();
    Http::assertSentCount(2);
});

test('reading an issue prevents a backup from reinstating its former skip or the resumed volume drop', function (bool $skip) {
    $reader = User::factory()->create();
    $target = $skip ? ['type' => 'issue', 'ref' => '42:77'] : ['type' => 'comic', 'ref' => '42'];
    restoreComicBackup($reader, ['plays' => [
        ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:93', 'outcome' => 'completed', 'watched_at' => '2024-01-02T12:00:00+00:00'],
        [...$target, 'provider' => 'comicvine', 'outcome' => 'dropped', 'watched_at' => '2024-01-03T12:00:00+00:00'],
    ]]);
    $copy = backupOf($reader);
    Http::fake(['*/issue/4000-77/*' => Http::response(['status_code' => 1, 'results' => [
        'id' => 77, 'volume' => ['id' => 42], 'cover_date' => '2001-01-31',
    ]])]);
    $this->actingAs($reader)->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:77']), ['watched_at' => 'now'])->assertCreated();
    restoreComicBackup($reader, $copy);
    $series = MediaItem::query()->where('type', 'comic')->sole();
    $state = app(LibraryStates::class)->resolveItem($reader, $series);
    expect(array_column(backupOf($reader)['plays'], 'outcome'))->toBe(['completed', 'completed'])
        ->and($state->status)->not->toBe(PositionStatus::Dropped)
        ->and($state->watchedEpisodes)->toBe(2)
        ->and($state->skippedEpisodes)->toBe(0);
})->with([false, true]);

test('resuming a partially restored drop carries only its missing issue into a new account and accepts its later return', function () {
    $reader = User::factory()->create();
    $file = ['plays' => [[
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'outcome' => 'dropped', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00',
        'undated_issue_refs' => ['42:93', '42:500'],
    ]]];
    restoreComicBackup($reader, $file);
    $this->actingAs($reader)->putJson(route('ui.media.status.update', ['type' => 'comic', 'ref' => '42']), ['status' => null])->assertOk();
    $partial = backupOf($reader);
    expect($partial['plays'])->toBe([])
        ->and(array_column($partial['undated_issue_reads'], 'ref'))->toBe(['42:93', '42:500'])
        ->and($partial['undated_issue_reads'][1])->toBe(['type' => 'issue', 'provider' => 'comicvine', 'ref' => '42:500']);
    $other = User::factory()->create();
    $first = restoreComicBackup($other, $partial);
    restoreComicBackup($other, $partial);
    expect($first->errors)->not->toBeEmpty()
        ->and(backupOf($other)['undated_issue_reads'])->toBe($partial['undated_issue_reads'])
        ->and(backupOf($other)['plays'])->toBe([]);
    $this->deleteJson(route('ui.media.plays.destroy', ['type' => 'issue', 'ref' => '42:93']))->assertOk();

    $series = MediaItem::query()->where('type', 'comic')->sole();
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($series, [...$catalog->index($series), new IssueEntry('500', '501', 'Back in print', 4)]);
    restoreComicBackup($reader, $file);
    restoreComicBackup($reader, $file);
    $again = backupOf($reader);
    expect($again['plays'])->toBe([])
        ->and(array_column($again['undated_issue_reads'], 'ref'))->toBe(['42:500'])
        ->and($again['undated_issue_reads'][0]['source_id'])->toBe('500')
        ->and(app(LibraryStates::class)->resolveItem($reader, $series)->status)->not->toBe(PositionStatus::Dropped);
    $restored = restoreComicBackup($other, $partial);
    restoreComicBackup($other, $partial);
    expect($restored->errors)->toBeEmpty()
        ->and(array_column(backupOf($other)['undated_issue_reads'], 'ref'))->toEqualCanonicalizing(['42:93', '42:500'])
        ->and(backupOf($other)['plays'])->toBe([])
        ->and(backupOf($reader)['undated_issue_reads'])->toBe($again['undated_issue_reads']);
});

test('only a consistent provider identity can wait for an undated issue to return', function () {
    $reader = User::factory()->create();
    $issue = ['type' => 'issue', 'provider' => 'comicvine', 'ref' => '42:500'];
    $run = restoreComicBackup($reader, ['undated_issue_reads' => [
        [...$issue, 'source_id' => '200'],
        [...$issue, 'source_id' => '42:500'],
        [...$issue, 'ref' => '42:501', 'source_id' => '500'],
        [...$issue, 'ref' => '42:bad'],
        [...$issue, 'ref' => '42:502', 'provider' => 'other'],
        [...$issue, 'ref' => '42:503', 'cycle' => 2],
        [...$issue, 'ref' => '42:504', 'source_id' => '504'],
        [...$issue, 'ref' => '42:504'],
    ]]);
    expect($run->errors)->not->toBeEmpty()
        ->and(backupOf($reader)['undated_issue_reads'])->toBe([[...$issue, 'ref' => '42:504']])
        ->and(backupOf(User::factory()->create())['undated_issue_reads'])->toBe([]);
    Http::assertSentCount(1);
});

test('clearing a paused volume also cancels a pending issue on this account alone', function () {
    $reader = User::factory()->create();
    $position = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    restoreComicBackup($reader, ['statuses' => [[
        ...$position, 'status' => 'on_hold', 'progress' => 3, 'set_at' => '2025-01-01T10:00:00+00:00',
    ]]]);
    $pending = ['undated_issue_reads' => [['type' => 'issue', 'provider' => 'comicvine', 'ref' => '42:500']]];
    restoreComicBackup($reader, $pending);
    $series = MediaItem::query()->where('type', 'comic')->sole();
    $copy = backupOf($reader);
    expect(array_column($copy['undated_issue_reads'], 'ref'))->toEqualCanonicalizing(['42:93', '42:77', '42:200', '42:500'])
        ->and($copy['statuses'][0]['progress'])->toBeNull()
        ->and(app(LibraryStates::class)->resolveItem($reader, $series)->watchedEpisodes)->toBe(3)
        ->and(app(BuildWatchStats::class)->execute($reader)['comic']->amount)->toBe(3);

    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    $this->actingAs($reader)->deleteJson(route('ui.media.plays.destroy', ['type' => 'comic', 'ref' => '42']))->assertOk();
    restoreComicBackup($reader, $pending);
    expect(backupOf($reader)['undated_issue_reads'])->toBe([])
        ->and(backupOf($other)['undated_issue_reads'])->toBe($copy['undated_issue_reads']);

    $catalog = app(IssueCatalog::class);
    $catalog->refresh($series, [...$catalog->index($series), new IssueEntry('500', '501', 'Back in print', 4)]);
    restoreComicBackup($reader, ['undated_issue_reads' => $copy['undated_issue_reads']]);
    restoreComicBackup($other, $pending);
    expect(backupOf($reader)['undated_issue_reads'])->toBe([])
        ->and(app(LibraryStates::class)->resolveItem($reader, $series)->watchedEpisodes)->toBe(0)
        ->and(app(LibraryStates::class)->resolveItem($other, $series)->watchedEpisodes)->toBe(4)
        ->and(array_column(backupOf($other)['undated_issue_reads'], 'source_id'))->toEqualCanonicalizing(['93', '77', '200', '500']);
});

test('unmarking an issue after it returns clears the pending match in its original completion', function (bool $whole) {
    $reader = User::factory()->create();
    $file = ['plays' => [[
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '42',
        'outcome' => 'completed', 'amount' => 3, 'watched_at' => '2025-03-01T10:00:00+00:00',
        'undated_issue_refs' => ['42:93', '42:500', '42:501'],
    ]]];
    restoreComicBackup($reader, $file);
    $series = MediaItem::query()->where('type', 'comic')->sole();
    $catalog = app(IssueCatalog::class);
    $index = $catalog->index($series);
    $index[] = new IssueEntry('500', '501', 'Back in print', 4);
    $catalog->refresh($series, $index);
    $issue = $series->children()->where('provider_ref', '42:500')->sole();
    app(MarkWatched::class)->execute($reader, $issue, WatchedAt::now());
    app(UnmarkWatched::class)->execute($reader, $whole ? $series : $issue);
    $copy = backupOf($reader);
    if ($whole) {
        expect($copy['plays'])->toBeEmpty();
    } else {
        expect($copy['plays'][0]['pending_issue_refs'])->toBe(['42:501'])
            ->and($copy['plays'][0]['undated_issue_refs'])->toBe(['42:93']);
    }
    $index[] = new IssueEntry('501', '502', 'Another issue', 5);
    $catalog->refresh($series, $index);
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    restoreComicBackup($reader, $file);
    foreach ([$reader, $other] as $user) {
        $state = app(LibraryStates::class)->resolveItem($user, $series);
        expect($state->watchedEpisodes)->toBe($whole ? 0 : 2)
            ->and(app(LibraryStates::class)->resolveItem($user, $issue)->watched)->toBeFalse();
    }
})->with([false, true]);

test('a read-only backup anchors a legacy counter before the volume changes order', function (string $attempt) {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
    $closed = in_array($attempt, ['completed', 'dropped'], true);
    Play::factory()->dropped()->create([...$position, 'amount' => 1, 'watched_at' => '2019-01-01', 'source' => 'ui']);
    if ($closed) {
        Play::factory()->create([...$position, 'amount' => 2, 'outcome' => $attempt, 'watched_at' => '2020-05-01', 'source' => 'ui']);
    } else {
        MediaUserState::factory()->create([...$position, 'status' => $attempt, 'progress' => 2, 'created_at' => '2020-05-01']);
    }
    projectLibrary($reader);

    $catalog = app(IssueCatalog::class);
    $order = fn (array $ids) => array_map(fn (int $id, int $i) => new IssueEntry((string) $id, (string) $i, "Volume $id", $i), $ids, array_keys($ids));
    $catalog->refresh($series, $order([100, 101, 102, 103]));
    $copy = backupOf($reader);
    expect($copy['plays'][0]['prior_attempt'])->toBeTrue()
        ->and($copy['plays'][0]['undated_issue_refs'])->toBe([])
        ->and($copy['plays'][0]['amount'])->toBe(1)
        ->and($closed ? $copy['plays'][1]['undated_issue_refs'] : array_column($copy['undated_issue_reads'], 'ref'))->toBe(['42:100', '42:101'])
        ->and(array_column($copy['statuses'], 'status'))->toBe($attempt === 'on_hold' ? ['on_hold'] : [])
        ->and(array_column($copy['statuses'], 'progress'))->toBe($attempt === 'on_hold' ? [null] : [])
        ->and($reader->plays()->where('issues_mapped', true)->exists())->toBeFalse()
        ->and($reader->mediaStates()->value('progress'))->toBe($closed ? null : 2)
        ->and(DB::table('undated_issue_reads')->count())->toBe(0);

    $catalog->refresh($series, $order([103, 100, 101, 102]));
    projectLibrary($reader);
    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    restoreComicBackup($other, $copy);
    foreach ([$reader, $other] as $user) {
        $state = app(LibraryStates::class)->resolveItem($user, $series);
        expect($state->watchedEpisodes)->toBe(2)
            ->and($state->nextEpisode?->ref)->toBe('42:103')
            ->and($state->status?->value)->toBe(match ($attempt) {
                'dropped', 'on_hold' => $attempt,
                default => null,
            })
            ->and(backupOf($user)['plays'])->toBe($copy['plays'])
            ->and(backupOf($user)['undated_issue_reads'])->toBe($copy['undated_issue_reads']);
    }
    Http::assertNothingSent();
})->with(['in_progress', 'on_hold', 'completed', 'dropped']);

test('an incomplete local reading order leaves both the legacy count and earlier attempts intact', function (bool $open) {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
    Play::factory()->dropped()->create([...$position, 'watched_at' => '2021-01-01', 'amount' => 1]);
    if ($open) {
        MediaUserState::factory()->onHold()->create([...$position, 'progress' => 2]);
    } else {
        Play::factory()->create([...$position, 'watched_at' => '2022-01-01', 'amount' => 2]);
    }
    foreach ([1, 2, 4] as $i) {
        MediaItem::factory()->comic()->create([
            'parent_id' => $series->id, 'type' => 'issue', 'number' => $i, 'provider_ref' => '42:'.$i, 'source_id' => (string) $i,
        ]);
    }
    projectLibrary($reader);
    $copy = backupOf($reader);
    expect(array_column($copy['plays'], 'amount'))->toBe($open ? [1] : [1, 2])
        ->and(array_column($copy['plays'], 'prior_attempt'))->toBe([])
        ->and(array_column($copy['plays'], 'undated_issue_refs'))->toBe([])
        ->and(array_column($copy['statuses'], 'progress'))->toBe($open ? [2] : [])
        ->and($copy['undated_issue_reads'])->toBe([]);
    Http::assertNothingSent();
})->with([false, true]);

test('a disabled module still exports full local orders in batches without queries per volume', function () {
    config(['tracker.comicvine.api_key' => null]);
    $reader = User::factory()->create();
    $add = function (int $ref, bool $open, int $count = 3) use ($reader) {
        $series = MediaItem::factory()->comic()->create(['provider_ref' => (string) $ref, 'metadata' => ['issues' => $count]]);
        $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
        if ($open) {
            MediaUserState::factory()->onHold()->create([...$position, 'progress' => $count - 1]);
        } else {
            Play::factory()->create([...$position, 'amount' => null]);
        }
        foreach (range(1, $count) as $i) {
            $id = (string) ($ref * 1000 + $i);
            MediaItem::factory()->comic()->create([
                'type' => 'issue', 'parent_id' => $series->id, 'number' => $i, 'source_id' => $id, 'provider_ref' => "$ref:$id",
            ]);
        }
    };
    $measure = function () use ($reader) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $copy = backupOf($reader);
        DB::disableQueryLog();

        return [$copy, count(DB::getQueryLog())];
    };

    $add(1, false);
    $add(2, true);
    [, $baseline] = $measure();
    foreach (range(3, 10) as $ref) {
        $add($ref, $ref % 2 === 0);
    }
    [$page, $queries] = $measure();
    expect($queries)->toBe($baseline)
        ->and(array_column($page['plays'], 'amount'))->toBe(array_fill(0, 5, 3))
        ->and($page['undated_issue_reads'])->toHaveCount(10);
    $add(11, false, 716);
    $add(12, true, 716);
    $copy = backupOf($reader);
    $full = collect($copy['plays'])->firstWhere('ref', '11');
    expect($full['amount'])->toBe(716)
        ->and($full['undated_issue_refs'])->toHaveCount(716)
        ->and($copy['undated_issue_reads'])->toHaveCount(725)
        ->and(array_column($copy['undated_issue_reads'], 'ref'))->toContain('12:12715')->not->toContain('12:12716');
    Http::assertNothingSent();
});

test('clearing an unconverted series cannot be undone by a backup of its old counter or the same known issues', function (string $status) {
    $reader = User::factory()->create();
    $position = ['provider' => 'comicvine', 'type' => 'comic', 'ref' => '42'];
    $file = $status === 'completed'
        ? ['plays' => [[...$position, 'outcome' => 'completed', 'amount' => 2, 'watched_at' => '2025-03-01T10:00:00+00:00']]]
        : ['statuses' => [[...$position, 'status' => $status, 'progress' => 2, 'set_at' => '2025-03-01T10:00:00+00:00']]];
    restoreComicBackup($reader, $file);
    $comic = MediaItem::query()->where('type', 'comic')->sole();
    $known = backupOf($reader);
    expect(app(LibraryStates::class)->resolveItem($reader, $comic)->watchedEpisodes)->toBe(2);
    app(UnmarkWatched::class)->execute($reader, $comic);
    restoreComicBackup($reader, $known);
    expect(app(LibraryStates::class)->resolveItem($reader, $comic)->watchedEpisodes)->toBe(0);
    restoreComicBackup($reader, $file);
    expect(app(LibraryStates::class)->resolveItem($reader, $comic)->watchedEpisodes)->toBe(0);
})->with(['in_progress', 'on_hold', 'completed']);

test('restoring 716 standalone issues checks corrections by series and reports only newly added readings', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '47', 'metadata' => ['issues' => 716]]);
    $order = array_map(fn (int $id) => new IssueEntry((string) $id, (string) $id, 'Issue '.$id, $id - 1), range(1, 716));
    app(IssueCatalog::class)->refresh($series, $order);
    $file = ['undated_issue_reads' => array_map(fn (int $id) => [
        'provider' => 'comicvine', 'type' => 'issue', 'ref' => '47:'.$id,
    ], range(1, 716))];
    $reads = $writes = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads, &$writes) {
        if (str_starts_with($query->sql, 'select "provider_ref" from "issue_read_references"')) {
            $reads++;
        }
        if (str_starts_with($query->sql, 'insert or ignore into "undated_issue_reads"')) {
            $writes++;
        }
    });
    $first = restoreComicBackup($reader, $file);
    expect($first->summary)->toContain('716 issues restored without a reading date.')
        ->and($reads)->toBeLessThanOrEqual(1)
        ->and($writes)->toBeLessThanOrEqual(4);
    $second = restoreComicBackup($reader, $file);
    expect($second->summary)->not->toContain('without a reading date')
        ->and(backupOf($reader)['undated_issue_reads'])->toHaveCount(716)
        ->and($reader->plays()->count())->toBe(0);
    Http::assertNothingSent();
});

test('clearing a counter offline prevents the same backup from reviving it without blocking a new start', function (string $attempt, int $count, ?int $length) {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create([
        'provider_ref' => '42', 'metadata' => $length === null ? null : ['issues' => $length],
    ]);
    $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
    $closed = in_array($attempt, ['completed', 'dropped'], true);
    if ($closed) {
        Play::factory()->create([...$position, 'outcome' => $attempt, 'amount' => $count, 'watched_at' => '2024-01-01']);
    } else {
        MediaUserState::factory()->create([...$position, 'status' => $attempt, 'progress' => $count]);
    }
    projectLibrary($reader);
    expect($series->children()->exists())->toBeFalse();
    $copy = backupOf($reader);
    expect($closed ? $copy['plays'][0]['amount'] : $copy['statuses'][0]['progress'])->toBe($count)
        ->and($copy['undated_issue_reads'])->toBeEmpty();

    app(UnmarkWatched::class)->execute($reader, $series);
    restoreComicBackup($reader, $copy);
    expect($reader->mediaStates()->exists())->toBeFalse()
        ->and($reader->plays()->exists())->toBeFalse()
        ->and(backupOf($reader)['undated_issue_reads'])->toBe([])
        ->and($series->children()->exists())->toBeFalse();
    Http::assertNothingSent();

    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    expect($closed ? $other->plays()->sole()->amount : $other->mediaStates()->sole()->progress)->toBe($count);
    app(IssueCatalog::class)->refresh($series, [
        new IssueEntry('93', '0', 'Opening', 0, '2001-01-01'),
        new IssueEntry('77', '1', 'Next', 1, '2001-02-01'),
        new IssueEntry('200', '500', 'A new writer', 2, '2001-03-01'),
        new IssueEntry('201', '501', 'Afterwards', 3, '2001-04-01'),
    ]);
    $issue = $series->children()->where('provider_ref', '42:200')->sole();
    expect(app(IssueReadings::class)->openingGap($reader, $issue))->toHaveCount(2);
    app(MarkWatched::class)->execute($reader, $issue, WatchedAt::now());
    restoreComicBackup($reader, $copy);
    expect($reader->plays()->sole()->media_item_id)->toBe($issue->id)
        ->and($reader->mediaStates()->exists())->toBeFalse()
        ->and(app(LibraryStates::class)->resolveItem($reader, $series)->watchedEpisodes)->toBe(1)
        ->and($closed ? $other->plays()->sole()->amount : $other->mediaStates()->sole()->progress)->toBe($count);

    app(ClearUserData::class)->execute($reader);
    restoreComicBackup($reader, $copy);
    expect($closed ? $reader->plays()->sole()->amount : $reader->mediaStates()->sole()->progress)->toBe($count);
    Http::assertNothingSent();
})->with([
    'paused' => ['on_hold', 2, 4],
    'in progress' => ['in_progress', 2, 4],
    'finished' => ['completed', 2, 4],
    'dropped' => ['dropped', 2, 4],
    'unknown length' => ['completed', 2, null],
]);

test('clearing seven reads from a four issue index keeps the correction when the full index arrives', function (bool $closed) {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
    if ($closed) {
        Play::factory()->create([...$position, 'outcome' => 'completed', 'amount' => 7, 'watched_at' => '2024-01-01']);
    } else {
        MediaUserState::factory()->onHold()->create([...$position, 'progress' => 7]);
    }
    $catalog = app(IssueCatalog::class);
    $index = array_map(fn (int $id) => new IssueEntry((string) $id, (string) $id, '#'.$id, $id - 1), range(1, 7));
    $catalog->refresh($series, array_slice($index, 0, 4));
    projectLibrary($reader);

    $copy = backupOf($reader);
    expect($closed ? $copy['plays'][0]['amount'] : $copy['statuses'][0]['progress'])->toBe(7)
        ->and($copy['undated_issue_reads'])->toBe([]);
    app(UnmarkWatched::class)->execute($reader, $series);
    restoreComicBackup($reader, $copy);
    expect($reader->mediaStates()->exists())->toBeFalse()
        ->and($reader->plays()->exists())->toBeFalse()
        ->and(DB::table('issue_read_references')->where('user_id', $reader->id)->pluck('provider_ref')->all())->toBe(['42']);

    $other = User::factory()->create();
    restoreComicBackup($other, $copy);
    $catalog->refresh($series, $index);
    restoreComicBackup($reader, $copy);
    foreach ([$reader, $other] as $user) {
        projectLibrary($user);
        expect(app(LibraryStates::class)->resolveItem($user, $series)->watchedEpisodes)->toBe($user->is($reader) ? 0 : 7);
    }

    $issue = ['type' => 'issue', 'provider' => 'comicvine', 'ref' => '42:7', 'source_id' => '7'];
    restoreComicBackup($reader, ['undated_issue_reads' => [$issue]]);
    restoreComicBackup($reader, $copy);
    expect(array_column(backupOf($reader)['undated_issue_reads'], 'ref'))->toBe(['42:7'])
        ->and(app(LibraryStates::class)->resolveItem($reader, $series)->watchedEpisodes)->toBe(1);
    Http::assertNothingSent();
})->with([false, true]);

test('clearing a volume offline keeps the prior completion without reviving progress on restore', function () {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
    Play::factory()->create([...$position, 'amount' => 2, 'watched_at' => '2024-01-01']);
    Play::factory()->dropped()->create([...$position, 'amount' => null, 'watched_at' => '2024-02-01']);
    projectLibrary($reader);
    $copy = backupOf($reader);

    app(UnmarkWatched::class)->execute($reader, $series);
    restoreComicBackup($reader, $copy);
    expect($reader->plays()->sole()->amount)->toBe(2)
        ->and($reader->plays()->sole()->issues_mapped)->toBeTrue()
        ->and($series->children()->exists())->toBeFalse()
        ->and(backupOf($reader)['plays'][0]['amount'])->toBe(2);
    Http::assertNothingSent();
});

test('restoring an issue with a missing local source id verifies the index once and never trusts a contradictory backup', function (bool $dated) {
    $reader = User::factory()->create();
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($series, [
        new IssueEntry('93', '0', 'Opening', 0),
        new IssueEntry('77', '1', 'Next', 1),
        new IssueEntry('200', '500', 'A new writer', 2),
        new IssueEntry('201', '500A', 'Afterwards', 3),
    ]);
    $issue = $series->children()->where('provider_ref', '42:77')->sole();
    $issue->update(['source_id' => null]);
    $section = $dated ? 'plays' : 'undated_issue_reads';
    $position = ['provider' => 'comicvine', 'type' => 'issue', 'ref' => '42:77'];
    $entry = $dated
        ? [...$position, 'outcome' => 'completed', 'watched_at' => '2025-03-01T10:00:00+00:00']
        : $position;

    $wrong = restoreComicBackup($reader, [$section => [[...$entry, 'source_id' => '93']]]);
    expect($wrong->errors)->not->toBeEmpty()
        ->and(backupOf($reader)[$section])->toBe([])
        ->and($issue->refresh()->source_id)->toBeNull();
    Http::assertNothingSent();

    $file = [$section => [[...$entry, 'source_id' => '77']]];
    $restore = restoreComicBackup($reader, $file);
    restoreComicBackup($reader, $file);
    expect($restore->errors)->toBeEmpty()
        ->and($issue->refresh()->source_id)->toBe('77')
        ->and(array_column(backupOf($reader)[$section], 'source_id'))->toBe(['77'])
        ->and(app(LibraryStates::class)->resolveItem($reader, $issue)->watched)->toBeTrue();
    Http::assertSentCount(1);
})->with([false, true]);
