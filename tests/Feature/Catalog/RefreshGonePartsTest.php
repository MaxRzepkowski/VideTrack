<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Media\RefreshTitle;
use App\Catalog\TitleStore;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

function refreshShow(): MediaItem
{
    $show = MediaItem::query()->where(['type' => 'show', 'provider_ref' => '1399'])->firstOrFail();
    // The provider's answers are cached; the refresh must see the new one.
    Cache::flush();
    app(RefreshTitle::class)->execute($show, 'en');

    return $show;
}

test('an episode the provider dropped goes when nobody holds anything on it', function () {
    $season1 = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season1);
    app(TitleStore::class)->persist('show', '1399', 'en');

    $season1['episodes'] = array_slice($season1['episodes'], 0, 1);
    refreshShow();

    expect(MediaItem::query()->where('provider_ref', '1399:1:2')->exists())->toBeFalse()
        ->and(MediaItem::query()->where('provider_ref', '1399:1:1')->exists())->toBeTrue();
});

test('an episode the provider dropped stays when somebody watched it', function () {
    $season1 = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season1);
    $episode = app(TitleStore::class)->persist('episode', '1399:1:2', 'en');
    app(MarkWatched::class)->execute(User::factory()->create(), $episode, WatchedAt::at(CarbonImmutable::now()));

    $season1['episodes'] = array_slice($season1['episodes'], 0, 1);
    refreshShow();

    expect($episode->fresh())->not->toBeNull();
});

test('a season answered with no episodes keeps the ones stored', function () {
    $season1 = jsonFixture('tmdb/season');
    fakeShowWithSeason1($season1);
    app(TitleStore::class)->persist('show', '1399', 'en');

    $season1['episodes'] = [];
    refreshShow();

    expect(MediaItem::query()->where('provider_ref', 'like', '1399:1:%')->count())->toBe(2);
});
