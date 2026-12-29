<?php

use App\Catalog\Data\IssueEntry;
use App\Catalog\MediaItemSummaries;
use App\Library\LibraryStates;
use App\Library\WatchCycleSummaryResolver;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
});

function seriesForCounter(array $positions): MediaItem
{
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    foreach ($positions as $offset => $number) {
        $id = (string) (100 + $offset);
        MediaItem::factory()->comic()->create([
            'parent_id' => $series->id, 'type' => 'issue', 'number' => $number,
            'provider_ref' => '42:'.$id, 'source_id' => $id,
            'metadata' => ['issueNumber' => (string) $number],
        ]);
    }

    return $series;
}

test('a damaged order preserves a legacy count without marking the next available issue', function (string $attempt, array $positions, bool $missingIdentity = false) {
    $reader = User::factory()->create();
    $series = seriesForCounter($positions);
    if ($missingIdentity) {
        $series->children()->where('number', 2)->update(['source_id' => null]);
    }
    $position = ['user_id' => $reader->id, 'media_item_id' => $series->id];
    Play::factory()->dropped()->create([...$position, 'watched_at' => '2021-01-01', 'amount' => 1]);
    if (in_array($attempt, ['completed', 'dropped'], true)) {
        Play::factory()->create([...$position, 'outcome' => $attempt, 'watched_at' => '2022-01-01', 'amount' => 2]);
    } else {
        MediaUserState::factory()->create([...$position, 'status' => $attempt, 'progress' => 2]);
    }

    projectLibrary($reader);
    $states = app(LibraryStates::class);
    foreach ($series->listedChildren as $issue) {
        expect($states->resolveItem($reader, $issue)->watched)->toBeFalse($issue->provider_ref);
    }
    $state = $states->resolveItem($reader, $series);
    $cycle = app(WatchCycleSummaryResolver::class)->resolve($reader, $series)[0];
    expect($state->progress)->toBe(2)
        ->and($state->watchedEpisodes)->toBe(2)
        ->and($state->airedEpisodes)->toBe(4)
        ->and($state->remainingEpisodes)->toBe(2)
        ->and($state->nextEpisode)->toBeNull()
        ->and($state->status?->value)->toBe($attempt === 'completed' ? null : $attempt)
        ->and($cycle->watchedEpisodes)->toBe(2)
        ->and($cycle->airedEpisodes)->toBe(4)
        ->and($cycle->completed)->toBeFalse()
        ->and($reader->plays()->where('issues_mapped', true)->exists())->toBeFalse()
        ->and(DB::table('undated_issue_reads')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'paused with a missing middle issue' => ['on_hold', [1, 3, 4]],
    'closed with a missing middle issue' => ['completed', [1, 3, 4]],
    'dropped with a missing last issue' => ['dropped', [1, 2, 3]],
    'repeated position' => ['in_progress', [1, 3, 3, 4]],
    'missing identity' => ['on_hold', [1, 2, 3, 4], true],
]);

test('a count beyond a complete local order covers the known issues without shrinking the original', function () {
    $reader = User::factory()->create();
    $series = seriesForCounter([1, 2, 3, 4]);
    MediaUserState::factory()->for($reader)->for($series, 'mediaItem')->create(['progress' => 7]);
    projectLibrary($reader);

    $states = app(LibraryStates::class);
    foreach ($series->listedChildren as $issue) {
        expect($states->resolveItem($reader, $issue)->watched)->toBeTrue();
    }
    $state = $states->resolveItem($reader, $series);
    $cycle = app(WatchCycleSummaryResolver::class)->resolve($reader, $series)[0];
    expect($state->watchedEpisodes)->toBe(4)
        ->and($cycle->watchedEpisodes)->toBe(4)
        ->and($cycle->completed)->toBeTrue()
        ->and($reader->mediaStates()->sole()->progress)->toBe(7)
        ->and(DB::table('undated_issue_reads')->count())->toBe(0);
    Http::assertNothingSent();
});

test('repairing a gap resolves the counter while another reader keeps an explicit read of the third issue', function () {
    $reader = User::factory()->create();
    $other = User::factory()->create();
    $series = seriesForCounter([1, 3, 4]);
    $third = $series->children()->where('number', 3)->sole();
    MediaUserState::factory()->onHold()->for($reader)->for($series, 'mediaItem')->create(['progress' => 2]);
    Play::factory()->for($other)->for($third, 'mediaItem')->create(['outcome' => 'completed', 'watched_at' => '2025-03-01']);
    projectEveryLibrary();

    $states = app(LibraryStates::class);
    $comic = MediaItemSummaries::summary($series);
    $view = $states->forIssues($reader, $comic, [$comic, MediaItemSummaries::summary($third)], [
        new IssueEntry('100', '1', 'One', 0), new IssueEntry('101', '3', 'Three', 1), new IssueEntry('102', '4', 'Four', 2),
    ]);
    expect($view['comic:42']->nextEpisode)->toBeNull()
        ->and($view['comic:42']->watchedEpisodes)->toBe(2)
        ->and($view['issue:42:101']->watched)->toBeFalse()
        ->and($states->resolveItem($other, $third)->watched)->toBeTrue()
        ->and($states->resolveItem($other, $series)->watchedEpisodes)->toBe(1);

    $second = MediaItem::factory()->comic()->create([
        'parent_id' => $series->id, 'type' => 'issue', 'number' => 2,
        'provider_ref' => '42:103', 'source_id' => '103', 'metadata' => ['issueNumber' => '2'],
    ]);
    projectEveryLibrary();
    expect($states->resolveItem($reader, $second)->watched)->toBeTrue()
        ->and($states->resolveItem($reader, $third)->watched)->toBeFalse()
        ->and($states->resolveItem($reader, $series)->nextEpisode?->ref)->toBe('42:101')
        ->and($states->resolveItem($other, $third)->watched)->toBeTrue()
        ->and($states->resolveItem($other, $second)->watched)->toBeFalse()
        ->and($reader->mediaStates()->sole()->progress)->toBe(2)
        ->and($reader->plays()->count())->toBe(0);
    Http::assertNothingSent();
});
