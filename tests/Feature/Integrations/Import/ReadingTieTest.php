<?php

use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Enums\TaskRunStatus;
use App\Library\LibraryStates;
use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    enableComicsModule();
    Storage::fake('local');
    $this->reader = User::factory()->create();
    $this->series = MediaItem::factory()->comic()->create(['provider_ref' => '45', 'metadata' => ['issues' => 1]]);
    app(IssueCatalog::class)->refresh($this->series, [new IssueEntry('77', '1', 'A known issue', 0)]);
    Http::fake([
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 93, 'volume' => ['id' => 45], 'store_date' => '2025-01-03'],
        ]]),
        '*/volume/4050-45/*' => Http::sequence()
            ->push(['status_code' => 102])
            ->push(['status_code' => 1, 'results' => [
                'id' => 45, 'name' => 'A recovered volume', 'count_of_issues' => 2,
                'issues' => [
                    ['id' => 77, 'issue_number' => '1'],
                    ['id' => 93, 'issue_number' => '2'],
                ],
            ]]),
    ]);
    $this->read = [
        'provider' => 'comicvine', 'type' => 'comic', 'ref' => '45',
        'outcome' => 'completed', 'amount' => 1, 'watched_at' => '2025-03-01T10:00:00+00:00',
    ];
});

/** @param list<array<string, mixed>> $plays */
function tiedReadingBackup(User $reader, array $plays): Closure
{
    $file = json_encode([
        'format' => 'videtrack-export', 'version' => 1,
        'plays' => $plays,
    ], JSON_THROW_ON_ERROR);

    return function () use ($file, $reader) {
        Storage::disk('local')->put('imports/ties.json', $file);

        return runImportFile($reader, 'videtrack', 'imports/ties.json');
    };
}

test('retrying a backup pairs tied readings with their own issues after a failed lookup', function () {
    $restore = tiedReadingBackup($this->reader, [
        [...$this->read, 'undated_issue_refs' => ['45:93']],
        [...$this->read, 'undated_issue_refs' => ['45:77']],
    ]);
    expect($restore()->errors)->not->toBeEmpty()
        ->and($this->reader->plays()->count())->toBe(0);
    Http::assertSentCount(1);

    foreach ([2, 3] as $pass) {
        expect($restore()->status)->toBe(TaskRunStatus::Success);
        $state = app(LibraryStates::class)->resolveItem($this->reader, $this->series->fresh());
        expect($state->watchedEpisodes)->toBe(2, "After restore $pass")
            ->and(array_column(backupOf($this->reader)['plays'], 'undated_issue_refs'))->toBe([['45:93'], ['45:77']]);
        Http::assertSentCount(3);
    }
});

test('a gap holds only later ties and preserves the earlier attempt on retry', function () {
    $known = [...$this->read, 'undated_issue_refs' => ['45:77']];
    $cleared = [...$this->read, 'undated_issue_refs' => []];
    $restore = tiedReadingBackup($this->reader, [
        $known,
        [...$this->read, 'undated_issue_refs' => ['45:93']],
        $cleared,
        [...$cleared, 'watched_at' => '2025-03-01T10:00:01+00:00'],
    ]);
    expect($restore()->errors)->not->toBeEmpty()
        ->and(array_column(backupOf($this->reader)['plays'], 'undated_issue_refs'))->toBe([['45:77'], []]);
    $first = $this->reader->plays()->oldest('id')->firstOrFail();
    Http::assertSentCount(1);

    expect($restore()->status)->toBe(TaskRunStatus::Success)
        ->and(array_column(backupOf($this->reader)['plays'], 'undated_issue_refs'))->toBe([['45:77'], ['45:93'], [], []])
        ->and($this->reader->plays()->oldest('id')->firstOrFail()->id)->toBe($first->id);
    Http::assertSentCount(3);
});

test('other volumes, outcomes, precisions and cycles remain independent of an unavailable mapping', function () {
    MediaItem::factory()->comic()->create(['provider_ref' => '46', 'metadata' => ['issues' => 1]]);
    $read = [...$this->read, 'watched_at' => '2025-03-01T12:00:00+00:00', 'undated_issue_refs' => []];
    $restore = tiedReadingBackup($this->reader, [
        [...$read, 'undated_issue_refs' => ['45:93']],
        [...$read, 'ref' => '46'],
        [...$read, 'outcome' => 'dropped'],
        [...$read, 'date_precision' => 'day'],
        [...$this->read, 'watched_at' => $read['watched_at'], 'cycle' => 2],
    ]);

    expect($restore()->errors)->not->toBeEmpty()
        ->and($this->reader->plays()->count())->toBe(4);
    Http::assertSentCount(1);
});

test('a malformed mapping does not block a valid tied reading on any restore', function () {
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    app(IssueCatalog::class)->refresh($series, [new IssueEntry('93', '1', 'A different volume', 0)]);
    $restore = tiedReadingBackup($this->reader, [
        [...$this->read, 'ref' => '42', 'undated_issue_refs' => ['87:93']],
        [...$this->read, 'ref' => '42', 'undated_issue_refs' => ['42:93']],
    ]);

    foreach ([1, 2] as $pass) {
        expect($restore()->errors)->not->toBeEmpty()
            ->and(array_column(backupOf($this->reader)['plays'], 'undated_issue_refs'))->toBe([['42:93']], "After restore $pass");
    }
    Http::assertNothingSent();
});
