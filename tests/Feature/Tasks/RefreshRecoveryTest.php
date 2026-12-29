<?php

use App\Enums\TaskRunStatus;
use App\Jobs\NotifyTodaysReleases;
use App\Jobs\RefreshCatalog;
use App\Jobs\RefreshCatalogBatch;
use App\Jobs\RefreshCollections;
use App\Models\ChangeCursor;
use App\Models\MediaItem;
use App\Models\TaskRun;
use App\Models\User;
use App\Tasks\Backups\AfterRestore;
use App\Tasks\CatalogRefresh\CatalogRemovals;
use App\Tasks\CatalogRefresh\RefreshQueue;
use App\Tasks\CatalogRefresh\RefreshReason;
use App\Tasks\CatalogRefresh\RefreshTally;
use App\Tasks\ScheduledTasks;
use App\Tasks\TaskName;
use App\Tasks\TaskWindows;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

test('clearing finished runs does not replay a successful weekly task in the same window', function () {
    $this->travelTo('2026-10-12 05:00:00'); // Monday, the scheduled weekly run.
    RefreshCollections::queueTask();
    expect(TaskRun::query()->sole()->status)->toBe(TaskRunStatus::Success);

    $this->travel(10)->minutes();
    $this->actingAs(User::factory()->admin()->create())
        ->delete(route('settings.tasks.destroy'))->assertRedirect();

    Queue::fake();
    $this->travel(20)->minutes();
    $this->artisan('tasks:catch-up')->assertSuccessful();

    Queue::assertNotPushed(RefreshCollections::class);

    $this->travelTo('2026-10-19 05:00:00');
    TaskWindows::queueDue(ScheduledTasks::all(), now());
    $this->artisan('tasks:catch-up')->assertSuccessful();
    Queue::assertPushed(RefreshCollections::class, 1);
});

test('a catalog batch retry still announces the title archived before it broke', function () {
    config(['queue.default' => 'database']);
    $user = User::factory()->create();
    $first = MediaItem::factory()->movie()->create(['title' => 'First Movie']);
    $second = MediaItem::factory()->movie()->create(['title' => 'Second Movie']);
    foreach ([$first, $second] as $position => $film) {
        $user->watchlist()->items()->create(['media_item_id' => $film->id, 'position' => $position + 1]);
    }
    Http::fake(['*' => Http::response([], 404)]);

    RefreshCatalog::queueTask();
    workOnce(); // Plan the batch.
    $interrupt = true;
    DB::listen(function (QueryExecuted $query) use (&$interrupt, $second): void {
        if ($interrupt && str_starts_with($query->sql, 'update "task_runs"')
            && collect($query->bindings)->contains(fn (mixed $value): bool => is_string($value) && str_contains($value, $second->title))) {
            $interrupt = false;
            throw new RuntimeException('Interrupted after the first title.');
        }
    });

    workOnce();
    expect($interrupt)->toBeFalse()
        ->and($first->refresh()->gone_at)->not->toBeNull()
        ->and($second->refresh()->gone_at)->toBeNull()
        ->and($user->notifications()->count())->toBe(0);

    workOnce(); // The worker retries the original batch payload.
    expect(TaskRun::query()->sole()->status)->toBe(TaskRunStatus::Success)
        ->and($second->refresh()->gone_at)->not->toBeNull();
    $details = TaskRun::query()->sole()->details;
    expect($details)->toHaveCount(2)
        ->and(implode(' ', $details))->toContain($first->title, $second->title);
    $notice = $user->notifications()->sole();
    expect($notice->data['event'])->toBe('titles_removed')
        ->and(array_column($notice->data['items'], 'ref'))->toEqualCanonicalizing([$first->provider_ref, $second->provider_ref]);
});

test('the first catalog batch respects the wait requested by the change feed', function () {
    config(['queue.default' => 'database']);
    MediaItem::factory()->movie()->create(['provider_ref' => '603']);
    $since = now()->subDay();
    foreach (['movie', 'show'] as $type) {
        ChangeCursor::query()->create(['provider' => 'tmdb', 'type' => $type, 'checked_until' => $since]);
    }
    MediaItem::factory()->show()->create();
    Http::fake(['*' => Http::response([], 429, ['Retry-After' => '3600'])]);

    RefreshCatalog::queueTask();
    workOnce(); // The change feed asks for an hour.
    Http::assertSentCount(1);
    workOnce(); // The first batch runs immediately.

    expect(Http::recorded()->map(fn (array $pair): string => parse_url($pair[0]->url(), PHP_URL_PATH))->all())
        ->toBe(['/3/movie/changes'])
        ->and(ChangeCursor::query()->where('checked_until', $since)->count())->toBe(2)
        ->and(DB::table('jobs')->sole()->available_at)->toBe(now()->addHour()->getTimestamp());
});

test('a morning restart sends available premieres and checks the rest when the provider resumes', function (bool $split) {
    config(['queue.default' => 'database']);
    $user = User::factory()->create();
    $ready = MediaItem::factory()->movie()->create(['provider_ref' => '601', 'release_date' => today()]);
    $late = MediaItem::factory()->movie()->create(['provider_ref' => '603', 'release_date' => null]);
    foreach ([$ready, $late] as $position => $movie) {
        $user->watchlist()->items()->create(['media_item_id' => $movie->id, 'position' => $position + 1]);
    }

    $movie = [...jsonFixture('tmdb/movie'), 'release_date' => today()->toDateString(), 'release_dates' => ['results' => []]];
    Http::fake([
        ...providerDictionaryFakes(),
        '*/movie/601*' => function () use ($movie, $split) {
            if ($split) {
                test()->travel(RefreshCatalogBatch::WORK_SECONDS + 1)->seconds();
            }

            return Http::response([...$movie, 'id' => 601]);
        },
        '*/movie/603*' => Http::sequence()->push([], 429, ['Retry-After' => '3600'])->push($movie),
    ]);

    $boot = function (): void {
        test()->artisan('tasks:catch-up')->assertSuccessful();
        DB::table('jobs')->whereNotIn('payload->displayName', [
            RefreshCatalog::class, RefreshCatalogBatch::class, NotifyTodaysReleases::class,
        ])->update(['queue' => 'other']);
    };
    $premieres = fn () => $user->notifications()->get()->where('data.event', 'premiere')->pluck('data.media.ref')->all();

    $boot();
    workOnce();
    workOnce();
    expect($premieres())->toBe(['601']);
    workOnce();
    expect($late->refresh()->release_date)->toBeNull();

    workOnce(); // Check the fresh data before waiting an hour.
    if ($split) {
        workOnce(); // The second batch reaches the provider limit.
    }
    expect(TaskRun::query()->where('name', TaskName::NotifyReleases->value)->where('status', TaskRunStatus::Success)->count())->toBe(2);
    expect($premieres())->toBe(['601']);
    $this->travel(1)->hour();
    $boot();
    workOnce(); // The provider resumes.
    workOnce(); // Only newly discovered releases remain.
    expect(DB::table('jobs')->where('queue', 'default')->count())->toBe(0);
    expect($late->refresh()->release_date?->isToday())->toBeTrue()
        ->and($premieres())->toEqualCanonicalizing(['601', '603']);
})->with(['single batch' => false, 'across batches' => true]);

test('retrying after the first account received a removal finishes the other account once', function () {
    config(['queue.default' => 'database']);
    $users = User::factory()->count(2)->create();
    $film = MediaItem::factory()->movie()->create();
    foreach ($users as $user) {
        $user->watchlist()->items()->create(['media_item_id' => $film->id, 'position' => 1]);
    }

    $legacy = MediaItem::factory()->movie()->create(['gone_at' => now()]);
    $carried = array_fill_keys($users->modelKeys(), [$legacy->id]);
    $run = TaskRun::queueTask(TaskName::RefreshCatalog->value);
    $run->markStarted();
    app(RefreshQueue::class)->markDue([$film->id], RefreshReason::Active);
    Http::fake(['*' => Http::response([], 404)]);
    RefreshCatalogBatch::dispatch($run, new RefreshTally(archived: $carried));

    $writes = 0;
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (str_starts_with($query->sql, 'insert into "notifications"') && ++$writes === 2) {
            throw new RuntimeException('Interrupted during the second notification.');
        }
    });
    workOnce();
    expect($users->sum(fn (User $user): int => $user->notifications()->count()))->toBe(1);

    workOnce();
    foreach ($users as $user) {
        $notice = $user->notifications()->sole();
        expect($notice->data['event'])->toBe('titles_removed')
            ->and(array_column($notice->data['items'], 'ref'))->toEqualCanonicalizing([$film->provider_ref, $legacy->provider_ref]);
    }
    expect(TaskRun::query()->sole()->summary)->toContain(__('tasks.summary_notifications_sent', ['count' => 2]));
});

test('a fresh catalog run inherits unsent archive notices after a restore', function (bool $clear, bool $back) {
    config(['queue.default' => 'database']);
    $user = User::factory()->create();
    $title = MediaItem::factory()->movie()->create(['provider_ref' => '603', 'gone_at' => now()]);
    $user->watchlist()->items()->create(['media_item_id' => $title->id, 'position' => 1]);
    $run = TaskRun::queueTask(TaskName::RefreshCatalog->value);
    $run->markStarted();
    (new CatalogRemovals($run->id))->record($title->id, [$user->id]);
    app(AfterRestore::class)->settle(DB::getDefaultConnection(), null);

    if ($clear) {
        $this->actingAs(User::factory()->admin()->create())->delete(route('settings.tasks.destroy'))->assertRedirect();
        expect($run->fresh())->toBeNull();
    }

    Http::fake([
        ...providerDictionaryFakes(),
        '*/movie/603*' => $back ? Http::response(jsonFixture('tmdb/movie')) : Http::response([], 404),
    ]);
    RefreshCatalog::queueTask();
    workOnce();
    workOnce();

    $fresh = TaskRun::query()->latest('id')->firstOrFail();
    expect($fresh->status)->toBe(TaskRunStatus::Success)
        ->and(DB::table('catalog_removals')->count())->toBe(0);
    if ($back) {
        expect($title->refresh()->gone_at)->toBeNull()
            ->and($user->notifications()->get()->where('data.event', 'titles_removed'))->toBeEmpty()
            ->and($fresh->summary)->not->toContain(__('tasks.summary_kept_with_user_data', ['count' => 1]));
    } else {
        expect($user->notifications()->sole()->data['media']['ref'])->toBe($title->provider_ref);
    }
})->with([
    'history preserved' => [false, false],
    'history cleared' => [true, false],
    'title restored upstream' => [false, true],
]);
