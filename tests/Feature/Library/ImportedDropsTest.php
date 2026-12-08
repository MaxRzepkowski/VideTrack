<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\LogProgress;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\UndoDrop;
use App\Enums\MediaUserStatus;
use App\Enums\PlayOutcome;
use App\Integrations\Import\Data\ImportDrop;
use App\Integrations\Import\Data\ImportStatus;
use App\Integrations\Import\Rows\MediaRow;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * A service read whole every day (or a file imported again) keeps telling the
 * same drops and statuses. What the user changed here since stands: a drop
 * taken back stays taken back, a status older than a drop here does not open
 * an attempt over it, and a drop the source tells after a new attempt closes
 * that attempt.
 */
beforeEach(function () {
    enableBooksModule();
    enableGamesModule();
});

/** @return list<string> the outcomes of the item's entries, oldest first */
function outcomesOf(User $user, MediaItem $item): array
{
    return Play::query()
        ->where('user_id', $user->id)
        ->where('media_item_id', $item->id)
        ->orderBy('watched_at')
        ->pluck('outcome')
        ->map(fn (PlayOutcome $outcome): string => $outcome->value)
        ->all();
}

function openStatusOf(User $user, MediaItem $item): ?MediaUserStatus
{
    return MediaUserState::query()->where('user_id', $user->id)->where('media_item_id', $item->id)->first()?->status;
}

function dropRow(MediaItem $item, ?string $at, ?int $amount = null): MediaRow
{
    return new MediaRow(subjectOf($item), drop: new ImportDrop($at === null ? null : CarbonImmutable::parse($at), $amount));
}

function statusRow(MediaItem $item, MediaUserStatus $status, ?string $at): MediaRow
{
    return new MediaRow(subjectOf($item), status: new ImportStatus($status, $at === null ? null : CarbonImmutable::parse($at)));
}

test('a drop taken back here does not come back with the next import of the same library', function (string $type) {
    $item = MediaItem::factory()->{$type}()->create();
    $user = User::factory()->create();
    runFakeImport($user, [dropRow($item, '2026-03-01 20:00', 120)]);

    app(UndoDrop::class)->execute($user, $item);
    $run = runFakeImport($user, [dropRow($item, '2026-03-01 20:00', 120)]);

    expect(outcomesOf($user, $item))->toBe([])
        ->and(openStatusOf($user, $item))->toBe(MediaUserStatus::InProgress)
        ->and($run->summary)->toContain('drops: 0');
})->with(['game', 'book']);

test('a show taken back from a drop is not dropped again by the next import', function () {
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $user = User::factory()->create();
    app(MarkWatched::class)->execute($user, episodeOf($show, 1, 1), WatchedAt::at(CarbonImmutable::parse('2026-03-01 20:00')));
    runFakeImport($user, [dropRow($show, '2026-03-01 20:00')]);

    app(UndoDrop::class)->execute($user, $show);
    runFakeImport($user, [dropRow($show, '2026-03-01 20:00')]);

    expect(outcomesOf($user, $show))->toBe([]);
});

test('a drop the source tells after the one taken back still comes in', function () {
    $game = MediaItem::factory()->game()->create();
    $user = User::factory()->create();
    runFakeImport($user, [dropRow($game, '2026-03-01 20:00')]);
    app(UndoDrop::class)->execute($user, $game);

    $run = runFakeImport($user, [dropRow($game, '2026-10-10 18:00')]);

    expect(outcomesOf($user, $game))->toBe(['dropped'])
        ->and(openStatusOf($user, $game))->toBeNull()
        ->and($run->summary)->toContain('drops: 1');
});

test('a status from before a drop here opens no attempt over it; one from after it starts over', function (string $setAt, bool $opens) {
    $book = MediaItem::factory()->book()->create();
    $user = User::factory()->create();
    app(DropAttempt::class)->execute($user, $book, WatchedAt::at(CarbonImmutable::parse('2026-05-01 20:00')));

    runFakeImport($user, [statusRow($book, MediaUserStatus::InProgress, $setAt)]);

    expect(openStatusOf($user, $book))->toBe($opens ? MediaUserStatus::InProgress : null)
        ->and(outcomesOf($user, $book))->toBe(['dropped']);
})->with([
    'reading since before the drop' => ['2026-03-01 20:00', false],
    'reading again after the drop' => ['2026-06-01 20:00', true],
]);

test('a status without a date opens nothing over a closed attempt, and opens a title never closed', function (?string $closed) {
    $book = MediaItem::factory()->book()->create();
    $user = User::factory()->create();
    $at = WatchedAt::at(CarbonImmutable::parse('2026-05-01 20:00'));
    match ($closed) {
        'dropped' => app(DropAttempt::class)->execute($user, $book, $at),
        'completed' => app(MarkWatched::class)->execute($user, $book, $at),
        default => null,
    };

    runFakeImport($user, [statusRow($book, MediaUserStatus::InProgress, null)]);

    expect(openStatusOf($user, $book))->toBe($closed === null ? MediaUserStatus::InProgress : null);
})->with(['dropped', 'completed', 'never closed' => [null]]);

test('a drop the source tells after an attempt started over closes that attempt', function () {
    $book = MediaItem::factory()->book()->create();
    $user = User::factory()->create();
    runFakeImport($user, [dropRow($book, '2023-03-01 20:00')]);
    runFakeImport($user, [statusRow($book, MediaUserStatus::InProgress, '2025-01-01 20:00')]);

    $run = runFakeImport($user, [dropRow($book, '2025-06-01 20:00', 80)]);

    expect(outcomesOf($user, $book))->toBe(['dropped', 'dropped'])
        ->and(openStatusOf($user, $book))->toBeNull()
        ->and($run->summary)->toContain('drops: 1');
});

test('a title standing dropped stays one drop however the source moves its date', function () {
    $book = MediaItem::factory()->book()->create();
    $user = User::factory()->create();
    runFakeImport($user, [dropRow($book, '2025-06-01 20:00')]);

    runFakeImport($user, [dropRow($book, '2025-06-03 09:00', 80)]);

    expect(outcomesOf($user, $book))->toBe(['dropped'])
        ->and(Play::query()->where('user_id', $user->id)->value('amount'))->toBe(80);
});

test('a drop without a date leaves an attempt open here as it is', function () {
    $game = MediaItem::factory()->game()->create();
    $user = User::factory()->create();
    app(LogProgress::class)->execute($user, $game, 90, null);

    $run = runFakeImport($user, [dropRow($game, null)]);

    expect(outcomesOf($user, $game))->toBe([])
        ->and(openStatusOf($user, $game))->toBe(MediaUserStatus::InProgress)
        ->and($run->summary)->toContain('drops: 0');
});

test('a drop turned into a completion on its own date does not come back beside it', function () {
    $movie = MediaItem::factory()->movie()->create();
    $user = User::factory()->create();
    runFakeImport($user, [dropRow($movie, '2026-03-01 20:00')]);
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::at(CarbonImmutable::parse('2026-03-01 20:00')));

    $run = runFakeImport($user, [dropRow($movie, '2026-03-01 20:00')]);

    expect(outcomesOf($user, $movie))->toBe(['completed'])
        ->and($run->summary)->toContain('drops: 0');
});
