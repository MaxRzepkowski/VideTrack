<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Media\PlanCatalogRefresh;
use App\Actions\Media\ResolveNowPlaying;
use App\Catalog\Data\IssueEntry;
use App\Catalog\IssueCatalog;
use App\Catalog\TitleStatus;
use App\Library\DayTurns;
use App\Library\WatchedAt;
use App\Models\LibraryEntry;
use App\Models\MediaItem;
use App\Models\User;
use App\Tasks\CatalogRefresh\RefreshReason;
use App\Tasks\TaskName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    enableComicsModule();
});

test('a newly listed issue returns a completed series to Currently reading on each local release day', function () {
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42']);
    $first = new IssueEntry('100', '0', 'Prelude', 0, '2025-01-01');
    $catalog = app(IssueCatalog::class);
    $catalog->refresh($series, [$first]);
    $issue = $series->children()->sole();
    $warsaw = User::factory()->create(['preferences' => ['timezone' => 'Europe/Warsaw']]);
    $newYork = User::factory()->create(['preferences' => ['timezone' => 'America/New_York']]);
    $entry = fn (User $reader) => LibraryEntry::query()->ofRoots()->where('user_id', $reader->id)->sole();
    $reading = fn (User $reader) => app(ResolveNowPlaying::class)->execute($reader);
    foreach ([$warsaw, $newYork] as $reader) {
        app(MarkWatched::class)->execute($reader, $issue, WatchedAt::now());
        expect($entry($reader)->watched)->toBeTrue()
            ->and($reading($reader))->toBeEmpty();
    }

    $catalog->refresh($series, [$first, new IssueEntry('101', '1A', 'Return', 1, '2026-10-11')]);
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);
    foreach ([$warsaw, $newYork] as $reader) {
        $before = $entry($reader);
        expect($before->aired_episodes)->toBe(1)
            ->and($before->next_episode_id)->toBeNull()
            ->and($reading($reader))->toBeEmpty();
    }

    $this->travelTo(CarbonImmutable::parse('2026-10-10T22:05:00Z'));
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);
    $after = $entry($warsaw);
    $shelf = $reading($warsaw);
    expect($after->watched)->toBeFalse()
        ->and($after->aired_episodes)->toBe(2)
        ->and($after->next_episode_id)->toBe($series->children()->where('provider_ref', '42:101')->sole()->id)
        ->and($shelf)->toHaveCount(1)
        ->and($shelf[0]->progress)->toBe(1)
        ->and($shelf[0]->nextPart->ref)->toBe('42:101')
        ->and($reading($newYork))->toBeEmpty();

    $this->travelTo(CarbonImmutable::parse('2026-10-11T04:05:00Z'));
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);
    expect($reading($newYork)[0]->nextPart->ref)->toBe('42:101')
        ->and($reading($warsaw))->toHaveCount(1);
    Http::assertNothingSent();
});

test('an issue at the edge of the catch-up window is counted from its publication day in both date formats', function (string $stored) {
    $reader = User::factory()->create(['preferences' => ['timezone' => 'UTC']]);
    $series = MediaItem::factory()->comic()->create(['provider_ref' => '42']);
    app(IssueCatalog::class)->refresh($series, [
        new IssueEntry('100', '0', 'Prelude', 0, '2025-01-01'),
        new IssueEntry('101', '1A', 'Return', 1, '2026-10-11'),
    ]);
    $next = $series->children()->where('provider_ref', '42:101')->sole();
    MediaItem::query()->whereKey($next)->toBase()->update(['release_date' => $stored]);
    app(MarkWatched::class)->execute($reader, $series->children()->where('number', 1)->sole(), WatchedAt::now());

    expect(LibraryEntry::query()->ofRoots()->sole()->aired_episodes)->toBe(1)
        ->and(MediaItem::query()->whereKey($next)->notYetAired(today())->exists())->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-10-11T00:05:00Z')->addDays(DayTurns::LOOKBACK_DAYS));
    runScheduledTask(TaskName::ProjectAiredEpisodes->value);

    expect(LibraryEntry::query()->ofRoots()->sole()->next_episode_id)->toBe($next->id)
        ->and(MediaItem::query()->whereKey($next)->notYetAired(today())->exists())->toBeFalse();
    Http::assertNothingSent();
})->with(['2026-10-11', '2026-10-11 00:00:00']);

test('a series read to the end without a follow is still checked for new issues every morning', function (?string $date) {
    $series = MediaItem::factory()->comic()->create(['status' => TitleStatus::Finished, 'release_date' => $date]);
    app(IssueCatalog::class)->refresh($series, [new IssueEntry('100', '1', 'Prelude', 0, '2025-01-01')]);
    app(MarkWatched::class)->execute(User::factory()->create(), $series->children()->sole(), WatchedAt::now());

    $plan = app(PlanCatalogRefresh::class)->execute();

    expect($plan->planned)->toBe([RefreshReason::Active->value => 1]);
    Http::assertNothingSent();
})->with([null, '2025-01-01']);
