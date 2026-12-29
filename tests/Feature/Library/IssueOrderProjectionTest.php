<?php

use App\Actions\Library\CaptureIssueReads;
use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Catalog\TitleStore;
use App\Events\Media\TitlePersisted;
use App\Library\Events\IssueReadsRestored;
use App\Library\Events\PlayAmountChanged;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

test('a shared issue reorder projects the final order once per account while preserving every mutation event', function () {
    enableComicsModule();
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $order = array_map(fn (int $id): IssueEntry => new IssueEntry((string) $id, (string) $id, "Issue $id", $id - 1), range(1, 4));
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($comic, $order);
    $completed = User::factory()->create();
    Play::factory()->for($completed)->for($comic, 'mediaItem')->create(['amount' => null]);
    projectLibrary($completed);
    $readers = User::factory()->count(40)->create();
    foreach ($readers as $i => $reader) {
        if ($i % 2 === 0) {
            MediaUserState::factory()->for($reader)->for($comic, 'mediaItem')->create(['status' => 'in_progress', 'progress' => 2]);
        } else {
            Play::factory()->dropped()->for($reader)->for($comic, 'mediaItem')->create(['amount' => 3]);
        }
    }

    $restored = $amounts = [];
    Event::listen(IssueReadsRestored::class, function (IssueReadsRestored $event) use (&$restored): void {
        $restored[] = $event->userId;
    });
    Event::listen(PlayAmountChanged::class, function (PlayAmountChanged $event) use (&$amounts): void {
        $amounts[] = $event->userId;
    });

    $queries = queriesRunBy(fn () => $catalog->refresh($comic, [new IssueEntry('99', '0', 'Prelude', 4), ...$order]));
    $accounts = [$completed->id, ...$readers->modelKeys()];
    expect($restored)->toEqualCanonicalizing($accounts)
        ->and($amounts)->toBe([$completed->id]);

    // A second pass that writes no changes still reads the held projection.
    $passes = array_filter($queries, fn (QueryExecuted $query): bool => str_contains($query->sql, 'from "library_entries"')
        && str_contains($query->sql, '"root_id" in (') && str_contains($query->sql, '"user_id" = ?'));
    $userLookups = array_filter($queries, fn (QueryExecuted $query): bool => str_contains($query->sql, 'from "users"'));
    expect($passes)->toHaveCount(count($accounts))
        ->and(array_map(fn (QueryExecuted $query) => $query->bindings[0], array_values($passes)))->toEqualCanonicalizing($accounts)
        ->and($userLookups)->toHaveCount(1);

    $roots = LibraryEntry::query()->where('media_item_id', $comic->id)->get()->keyBy('user_id');
    $first = $comic->listedChildren()->firstOrFail();
    expect($roots)->toHaveCount(count($accounts))
        ->and($roots->get($completed->id)->watched_episodes)->toBe(4)
        ->and($roots->get($readers[0]->id)->watched_episodes)->toBe(2)
        ->and($roots->get($readers[1]->id)->watched_episodes)->toBe(3)
        ->and($roots->pluck('next_episode_id')->unique()->all())->toBe([$first->id]);
    Http::assertNothingSent();
});

test('the first title projection includes mapped readers across an outer transaction', function () {
    enableComicsModule();
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    $catalog = app(IssueCatalog::class);
    $first = new IssueEntry('10', '1', 'Signal', 0);
    $catalog->refresh($comic, [$first]);
    $reader = User::factory()->create();
    Play::factory()->for($reader)->for($comic, 'mediaItem')->create(['amount' => null]);

    $announced = [];
    Event::listen(IssueReadsRestored::class, function (IssueReadsRestored $event) use (&$announced): void {
        $announced[] = $event->userId;
    });

    $queries = queriesRunBy(function () use ($catalog, $comic, $first, &$announced) {
        DB::transaction(function () use ($catalog, $comic, $first, &$announced): void {
            $readers = $catalog->sync($comic, [new IssueEntry('9', '0', 'Prelude', 1), $first]);
            Event::dispatch(new TitlePersisted($comic->id, $comic->type, readers: $readers));
            expect($announced)->toBe([]);
        });
    });

    expect($announced)->toBe([$reader->id])
        ->and(LibraryEntry::query()->where('media_item_id', $comic->id)->sole()->watched_episodes)->toBe(1)
        ->and(array_filter($queries, fn (QueryExecuted $query): bool => str_contains($query->sql, 'from "users"')))->toHaveCount(1);
    Http::assertNothingSent();
});

test('a count-only title refresh projects the preserved amount without a previous projection', function () {
    enableComicsModule();
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 4]]);
    $reader = User::factory()->create();
    $play = Play::factory()->for($reader)->for($comic, 'mediaItem')->create(['amount' => null]);
    Http::fake(['*/volume/*' => Http::response(['status_code' => 1, 'results' => [
        'id' => 42, 'name' => 'The Signal', 'count_of_issues' => 5,
    ]])]);

    $queries = queriesRunBy(fn () => app(TitleStore::class)->refresh($comic, 'en'));
    $projected = LibraryEntry::query()->where('media_item_id', $comic->id)->sole();
    expect($play->refresh()->amount)->toBe(4)
        ->and($projected->watched_episodes)->toBe(4)
        ->and($projected->aired_episodes)->toBe(5)
        ->and(array_filter($queries, fn (QueryExecuted $query): bool => str_contains($query->sql, 'from "users"')))->toHaveCount(1);
    Http::assertSentCount(1);
});

test('rolling back a reorder leaves the next individual write free to project immediately', function () {
    enableComicsModule();
    $comic = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => 1]]);
    $catalog = app(IssueCatalog::class);
    $first = new IssueEntry('10', '1', 'Signal', 0);
    $catalog->refresh($comic, [$first]);
    $reader = User::factory()->create();
    $play = Play::factory()->for($reader)->for($comic, 'mediaItem')->create(['amount' => 1]);
    $announced = [];
    Event::listen(IssueReadsRestored::class, function (IssueReadsRestored $event) use (&$announced): void {
        $announced[] = $event->userId;
    });

    expect(fn () => DB::transaction(function () use ($catalog, $comic, $first) {
        $catalog->refresh($comic, [new IssueEntry('9', '0', 'Prelude', 1), $first]);
        throw new RuntimeException('Roll back the new order.');
    }))->toThrow(RuntimeException::class, 'Roll back the new order.');
    expect($announced)->toBe([])
        ->and(LibraryEntry::query()->exists())->toBeFalse()
        ->and($play->refresh()->issues_mapped)->toBeFalse();

    app(CaptureIssueReads::class)->execute($reader, $comic->refresh());

    expect($announced)->toBe([$reader->id])
        ->and(LibraryEntry::query()->where('media_item_id', $comic->id)->sole()->watched_episodes)->toBe(1);
    Http::assertNothingSent();
});
