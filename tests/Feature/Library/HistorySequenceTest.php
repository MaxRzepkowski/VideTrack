<?php

use App\Actions\Library\LogProgress;
use App\Actions\Library\MarkWatched;
use App\Actions\Scrobble\ApplyScrobbleEvent;
use App\Catalog\MediaKind;
use App\Enums\PlayOutcome;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Library\LibraryProjector;
use App\Library\WatchedAt;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Process\Process;
use Tests\Support\HistorySequence;

function historyViewings(): array
{
    return Play::query()->with('mediaItem')->orderBy('id')->get()->map(fn (Play $play) => [
        $play->user_id, $play->mediaItem->source_id, $play->watched_at->toDateTimeString(), $play->outcome->value,
    ])->all();
}

function assertViewerProjection(iterable $users, array $items, MediaItem $show, MediaItem $season, array $progress, array $counts): void
{
    $entries = LibraryEntry::all()->keyBy(fn ($entry) => $entry->user_id.':'.$entry->media_item_id);
    foreach ($users as $viewer) {
        $entry = fn (MediaItem $title) => $entries->get($viewer->id.':'.$title->id);
        foreach ($items as $title => $media) {
            $index = $viewer->id.':'.$title;
            Assert::assertSame($progress[$index] ?? null, $entry($media)?->progress, "Projected $index progress");
            Assert::assertSame($counts[$index] ?? 0, $entry($media)?->plays ?? 0, "Projected $index plays");
        }
        $watched = (int) isset($counts[$viewer->id.':pilot']) + (int) isset($counts[$viewer->id.':finale']);
        foreach ([$season, $show] as $container) {
            $row = $entry($container);
            Assert::assertSame([$watched, $watched === 2], [$row?->watched_episodes ?? 0, $row?->watched ?? false], "Projected $viewer->id $container->type");
        }
    }
}

test('delivered history matches the decisions of both viewers through two rebuilds', function () {
    enableGamesModule();
    enableBooksModule();
    $users = User::factory()->count(2)->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-02']]);
    $season = seasonOf($show, 1);
    $items = [
        'pilot' => episodeOf($show, 1, 1),
        'finale' => episodeOf($show, 1, 2),
        'movie' => MediaItem::factory()->movie()->create(),
        'book' => MediaItem::factory()->book()->create(),
        'game' => MediaItem::factory()->game()->create(),
    ];
    foreach ($items as $name => $item) {
        $item->update(['source_id' => $name]);
    }
    projectEveryLibrary();
    expect(projectionMissedEvents())->toBeFalse();
    $clock = CarbonImmutable::now();

    $delivery = null;
    $replay = function (array $steps) use (&$delivery, $users, $items, $show, $season, $clock) {
        $delivery = null;
        $plays = $progress = $counts = [];
        // Laravel must still deliver each action's after-commit events inside RefreshDatabase.
        DB::statement('SAVEPOINT replay');
        try {
            foreach ($steps as $step) {
                $delivery = $step['delivery'];
                $this->travelTo($clock->addMinutes($delivery));
                $user = $users[$step['user']];
                $name = $step['title'];
                $item = $items[$name];
                $value = $step['value'];
                $at = $clock->subMinutes($value);
                $key = $user->id.':'.$name;

                if ($name === 'game' || $name === 'book') {
                    $progress[$key] = $name === 'game' ? ($progress[$key] ?? 0) + $value : $value;
                    app(LogProgress::class)->execute($user, $item, $name === 'game' ? $value : null, $name === 'book' ? $value : null);
                } else {
                    if ($name !== 'movie' || ! isset($counts[$key])) {
                        $plays[] = [$user->id, $name, $at->toDateTimeString(), PlayOutcome::Completed->value];
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    }
                    if ($name === 'movie') {
                        app(ApplyScrobbleEvent::class)->execute($user, $item, new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, [], occurredAt: $at));
                    } else {
                        app(MarkWatched::class)->execute($user, $item, WatchedAt::at($at));
                    }
                }

                Assert::assertSame($plays, historyViewings(), 'Stored viewings');
                $open = MediaUserState::query()->with('mediaItem')->get()->mapWithKeys(fn ($row) => [$row->user_id.':'.$row->mediaItem->source_id => $row->progress])->sortKeys()->all();
                ksort($progress);
                Assert::assertSame($progress, $open, 'Open counters');

                assertViewerProjection($users, $items, $show, $season, $progress, $counts);
            }

            $kept = projectionRows();
            for ($pass = 1; $pass <= 2; $pass++) {
                projectEveryLibrary();
                Assert::assertSame($kept, projectionRows(), "Rebuild $pass");
            }
        } finally {
            DB::statement('ROLLBACK TO replay');
            DB::statement('RELEASE replay');
            $this->travelTo($clock);
        }
    };

    $first = (int) (getenv('HISTORY_SEED') === false ? 1 : getenv('HISTORY_SEED'));
    $count = (int) (getenv('HISTORY_RUNS') === false ? 3 : getenv('HISTORY_RUNS'));
    expect($count)->toBeGreaterThan(0);
    for ($seed = $first; $seed < $first + $count; $seed++) {
        $steps = HistorySequence::generate($seed);
        try {
            $replay($steps);
        } catch (Throwable $failure) {
            $firstDifference = [$delivery, $failure->getMessage()];
            if ($failure instanceof ExpectationFailedException) {
                $firstDifference[] = $failure->getComparisonFailure()?->getDiff();
            }
            $signature = fn (Throwable $e) => [$e::class, $e->getFile(), $e->getLine(), strtok($e->getMessage(), "\n")];
            $minimal = HistorySequence::reduce($steps, function ($candidate) use ($replay, $failure, $signature) {
                try {
                    $replay($candidate);
                } catch (Throwable $error) {
                    return $signature($error) === $signature($failure);
                }

                return false;
            });
            $git = new Process(['git', 'rev-parse', 'HEAD']);
            $revision = $git->run() === 0 ? trim($git->getOutput()) : 'unknown';
            $details = compact('revision', 'seed', 'clock', 'steps', 'firstDifference', 'minimal');
            throw new RuntimeException(json_encode($details, JSON_THROW_ON_ERROR)."\n".$failure->getMessage(), previous: $failure);
        }
    }
});

test('a deferred batch records the requested identities even before its projection closes', function () {
    $user = User::factory()->create();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-02']]);
    $pilot = episodeOf($show, 1, 1);
    $pilot->update(['source_id' => 'pilot']);
    $finale = episodeOf($show, 1, 2);
    $finale->update(['source_id' => 'finale']);
    $at = CarbonImmutable::now();
    $expected = [];
    app(LibraryProjector::class)->deferring($user, function () use ($user, $pilot, $finale, $at, &$expected) {
        foreach (['pilot' => $pilot, 'finale' => $finale] as $identity => $item) {
            app(MarkWatched::class)->execute($user, $item, WatchedAt::at($at));
            $expected[] = [$user->id, $identity, $at->toDateTimeString(), PlayOutcome::Completed->value];
            expect(historyViewings())->toBe($expected);
        }
    });
    expect(LibraryEntry::where('media_item_id', $show->id)->sole()->watched)->toBeTrue();
    assertProjectionMatchesHistory();

    LibraryEntry::where('media_item_id', $show->id)->delete();
    expect(fn () => assertProjectionMatchesHistory())->toThrow(ExpectationFailedException::class);
    projectLibrary($user);

    // Rebuilding can hide a misattributed play from the projection check.
    Play::where('media_item_id', $pilot->id)->update(['media_item_id' => $finale->id]);
    projectLibrary($user);
    assertProjectionMatchesHistory();
    expect(fn () => Assert::assertSame($expected, historyViewings()))->toThrow(ExpectationFailedException::class);
});
