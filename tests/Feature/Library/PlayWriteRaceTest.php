<?php

use App\Actions\Library\DeletePlay;
use App\Actions\Library\UpdatePlay;
use App\Exceptions\IssueProgressConflict;
use App\Library\Data\PlayCorrection;
use App\Library\Events\PlayAmountChanged;
use App\Library\Events\PlayRemoved;
use App\Library\LibraryStates;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\UndoneDrop;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** The history panel loaded its play before another tab recorded a specific issue. */
function playBeforeIssueCapture(?int $amount): Play
{
    enableComicsModule();
    $entries = array_map(fn (int $number) => ['id' => 100 + $number, 'issue_number' => (string) $number], range(0, 3));
    Http::fake([
        '*/volume/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 42, 'name' => 'The Signal', 'issues' => $entries, 'count_of_issues' => count($entries),
        ]]),
        '*/issue/4000-103/*' => Http::response(['status_code' => 1, 'results' => ['volume' => ['id' => 42], 'id' => 103]]),
    ]);
    $reader = User::factory()->create();
    $volume = MediaItem::factory()->comic()->create(['provider_ref' => '42', 'metadata' => ['issues' => count($entries)]]);
    $play = Play::factory()->for($reader)->for($volume, 'mediaItem')->create(['amount' => $amount, 'watched_at' => '2020-05-01']);
    projectLibrary($reader);
    $stale = Play::query()->with(['user', 'mediaItem'])->findOrFail($play->id);

    test()->actingAs($reader)->postJson(route('ui.media.plays.store', ['type' => 'issue', 'ref' => '42:103']), ['watched_at' => 'now'])
        ->assertCreated();
    expect($stale->issues_mapped)->toBeFalse()
        ->and($stale->fresh()->issues_mapped)->toBeTrue();

    return $stale;
}

test('removing a play from an older tab also removes the issue reads linked since that tab opened', function () {
    $play = playBeforeIssueCapture(2);
    $reader = $play->user;
    $volume = $play->mediaItem;
    expect(DB::table('undated_issue_reads')->where('play_id', $play->id)->count())->toBe(2);

    app(DeletePlay::class)->execute($reader, $play);

    expect(DB::table('undated_issue_reads')->where('user_id', $reader->id)->count())->toBe(0)
        ->and(Play::query()->with('mediaItem')->sole()->mediaItem->provider_ref)->toBe('42:103')
        ->and(app(LibraryStates::class)->resolveItem($reader, $volume)->watchedEpisodes)->toBe(1);
});

test('a stale amount cannot turn a newly mapped reading back into a counter', function () {
    $play = playBeforeIssueCapture(null);
    Event::fake([PlayAmountChanged::class]);

    expect(fn () => app(UpdatePlay::class)->execute($play->user, $play, PlayCorrection::amount(null)))->toThrow(IssueProgressConflict::class);
    expect($play->fresh()->amount)->toBe(4);
    Event::assertNotDispatched(PlayAmountChanged::class);
});

test('a stale correction uses the actual previous amount and a repeated correction announces nothing', function () {
    enableBooksModule();
    $reader = User::factory()->create();
    $play = Play::factory()->for($reader)->for(MediaItem::factory()->book())->create(['amount' => 400]);
    $stale = $play->fresh();
    $play->update(['amount' => 320]);
    Event::fake([PlayAmountChanged::class]);

    $update = app(UpdatePlay::class);
    $update->execute($reader, $stale, PlayCorrection::amount(400));
    $update->execute($reader, $stale, PlayCorrection::amount(400));

    expect($play->refresh()->amount)->toBe(400);
    Event::assertDispatchedTimes(PlayAmountChanged::class, 1);
    Event::assertDispatched(PlayAmountChanged::class, fn (PlayAmountChanged $event): bool => $event->previous === 320 && $event->amount === 400);
});

test('a play another tab already deleted cannot be announced or remembered again', function () {
    enableBooksModule();
    $reader = User::factory()->create();
    $play = Play::factory()->dropped()->for($reader)->for(MediaItem::factory()->book())->create(['amount' => 200]);
    $stale = $play->fresh();
    $play->delete();
    Event::fake([PlayAmountChanged::class, PlayRemoved::class]);

    expect(fn () => app(UpdatePlay::class)->execute($reader, $stale, PlayCorrection::amount(250)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(DeletePlay::class)->execute($reader, $stale))->toThrow(ModelNotFoundException::class)
        ->and(UndoneDrop::query()->exists())->toBeFalse();
    Event::assertNotDispatched(PlayAmountChanged::class);
    Event::assertNotDispatched(PlayRemoved::class);
});
