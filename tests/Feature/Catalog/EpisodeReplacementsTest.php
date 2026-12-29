<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Library\SetFavorite;
use App\Actions\Media\RefreshTitle;
use App\Catalog\ExternalIdSource;
use App\Catalog\TitleStore;
use App\Events\Media\EpisodeCopiesFound;
use App\Library\LibraryStates;
use App\Library\WatchedAt;
use App\Models\ExternalIdMapping;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

test('a reissued episode carries its history into specials without a removal notice', function (bool $onSave) {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $viewer = User::factory()->create();
    $watch = app(MarkWatched::class);
    $watch->execute($viewer, $old, WatchedAt::releaseDate());
    app(SetFavorite::class)->execute($viewer, $old, true);
    $rating = Rating::factory()->for($viewer)->for($old, 'mediaItem')->create();
    $listed = ListItem::factory()->for($old, 'mediaItem')->create();
    $link = ExternalIdMapping::factory()->forItem($old, ExternalIdSource::Tvdb, '101')->create();
    $play = Play::query()->sole();
    $seasons[0]['episodes'][] = array_replace(array_pop($seasons[1]['episodes']), [
        'id' => 930003, 'season_number' => 0, 'episode_number' => 3,
    ]);
    Cache::flush();

    if ($onSave) {
        app(TitleStore::class)->persist('episode', '1399:0:3', 'en');
    } else {
        app(RefreshTitle::class)->execute($show, 'en');
    }

    $special = episodeOf($show, 0, 3);
    $states = app(LibraryStates::class);
    $state = $states->resolveItem($viewer, $special);
    expect($special->id)->toBe($old->id)
        ->and($special->source_id)->toBe('930003')
        ->and($special->gone_at)->toBeNull()
        ->and($state->watched)->toBeTrue()
        ->and($state->favorite)->toBeTrue()
        ->and($rating->refresh()->media_item_id)->toBe($special->id)
        ->and($listed->refresh()->media_item_id)->toBe($special->id)
        ->and($link->refresh()->provider_ref)->toBe('1399:0:3')
        ->and($play->refresh()->media_item_id)->toBe($special->id)
        ->and($states->resolveItem($viewer, seasonOf($show, 1))->airedEpisodes)->toBe(1)
        ->and($viewer->notifications()->where('data->event', 'titles_removed')->exists())->toBeFalse();

    $second = User::factory()->create();
    expect($watch->execute($second, $show, WatchedAt::releaseDate()))->toBe(3)
        ->and($special->plays()->count())->toBe(1);
})->with(['save' => true, 'refresh' => false]);

test('the first refresh of an older library keeps a watched episode named with symbols', function (string $title) {
    $seasons = tmdbShowSeasons();
    // Two episodes share a name and a date, so only their positions can tell them apart.
    $seasons[1]['episodes'][0]['name'] = $title;
    $seasons[1]['episodes'][0]['air_date'] = $seasons[1]['episodes'][1]['air_date'];
    $seasons[1]['episodes'][1]['name'] = $title;
    $show = changingShow($seasons);
    $first = episodeOf($show, 1, 1);
    $first->update(['source_id' => null]);
    $old = episodeOf($show, 1, 2);
    $source = $old->source_id;
    $old->update(['source_id' => null]);
    $viewer = User::factory()->create();
    app(MarkWatched::class)->execute($viewer, $old, WatchedAt::releaseDate());
    Cache::flush();

    $refresh = app(RefreshTitle::class);
    $refresh->execute($show, 'en');
    $refresh->execute($show, 'en');

    expect($first->refresh()->provider_ref)->toBe('1399:1:1')
        ->and($old->refresh()->gone_at)->toBeNull()
        ->and($old->source_id)->not->toBeNull()->toBe($source)
        ->and($old->provider_ref)->toBe('1399:1:2')
        ->and(Play::query()->sole()->media_item_id)->toBe($old->id)
        ->and($viewer->notifications()->where('data->event', 'titles_removed')->count())->toBe(0);
})->with(['!', '…', '◇◆']);

test('a restored episode with a symbolic title reclaims only an unused copy', function (bool $held) {
    $seasons = tmdbShowSeasons();
    $seasons[1]['episodes'][1]['name'] = '◇◆';
    $show = changingShow($seasons);
    $copy = episodeOf($show, 1, 2);
    $old = MediaItem::factory()->episode(seasonOf($show, 1), 2, $copy->release_date?->toDateString())->create([
        'provider_ref' => 'archived-original', 'title' => $copy->title, 'gone_at' => now(),
    ]);
    $viewer = User::factory()->create();
    Play::factory()->for($viewer)->for($old, 'mediaItem')->create();
    if ($held) {
        Play::factory()->for($copy, 'mediaItem')->create();
    }
    projectEveryLibrary();
    Cache::flush();

    app(RefreshTitle::class)->execute($show, 'en');

    expect($old->refresh()->gone_at !== null)->toBe($held)
        ->and($copy->fresh() !== null)->toBe($held)
        ->and($old->plays()->sole()->user_id)->toBe($viewer->id)
        ->and(Play::query()->count())->toBe($held ? 2 : 1)
        ->and($viewer->notifications()->where('data->event', 'titles_removed')->count())->toBe(0);
})->with(['unused' => false, 'another viewer watched the copy' => true]);

test('an episode recreated at the same position keeps its row', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $seasons[1]['episodes'][1]['id'] = 930003;
    Cache::flush();

    expect(app(TitleStore::class)->refresh($show, 'en'))->toBeEmpty()
        ->and(episodeOf($show, 1, 2)->id)->toBe($old->id)
        ->and($old->refresh()->source_id)->toBe('930003');
});

test('a delayed replacement restores an archived episode even in a recreated season', function (bool $legacy) {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $viewer = User::factory()->create();
    app(MarkWatched::class)->execute($viewer, $old, WatchedAt::releaseDate());
    if ($legacy) {
        $old->update(['source_id' => null]);
    }

    $season = $seasons[1];
    unset($seasons[1]);
    Cache::flush();
    $refresh = app(RefreshTitle::class);
    $refresh->execute($show, 'en');
    expect($old->refresh()->gone_at)->not->toBeNull();

    $season['id'] = 931000;
    $season['episodes'][1]['id'] = 930003;
    $seasons[1] = $season;
    Cache::flush();
    $refresh->execute($show, 'en');
    $refresh->execute($show, 'en');

    expect($old->refresh()->gone_at)->toBeNull()
        ->and($old->source_id)->toBe('930003')
        ->and($old->parent_id)->toBe(seasonOf($show, 1)->id)
        ->and($viewer->notifications()->where('data->event', 'titles_removed')->count())->toBe(1)
        ->and(Play::query()->sole()->media_item_id)->toBe($old->id);
})->with(['legacy' => true, 'known' => false]);

test('overlapping listings coalesce only if nobody holds the new episode', function (bool $held) {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $viewer = User::factory()->create();
    $watch = app(MarkWatched::class);
    $watch->execute($viewer, $old, WatchedAt::releaseDate());
    $seasons[2]['episodes'][] = array_replace($seasons[1]['episodes'][1], [
        'id' => 930003, 'season_number' => 2, 'episode_number' => 3,
    ]);
    Cache::flush();
    $store = app(TitleStore::class);
    $copy = $store->persist('episode', '1399:2:3', 'en');
    expect($copy->id)->not->toBe($old->id);
    $second = User::factory()->create();
    if ($held) {
        app(SetFavorite::class)->execute($second, $copy, true);
    }

    array_pop($seasons[1]['episodes']);
    Cache::flush();
    $store->refresh($show, 'en');

    expect(episodeOf($show, 2, 3)->id)->toBe($held ? $copy->id : $old->id)
        ->and($old->refresh()->gone_at !== null)->toBe($held)
        ->and($copy->fresh() !== null)->toBe($held);

    $watch->execute($second, $show, WatchedAt::releaseDate());
    expect(Play::query()->where('user_id', $second->id)->count())->toBe(4)
        ->and(Play::query()->where('user_id', $viewer->id)->sole()->media_item_id)->toBe($old->id);
})->with(['free' => false, 'another account has a favorite' => true]);

test('a failed refresh restores the unused copy and leaves both positions intact', function () {
    $seasons = tmdbShowSeasons();
    $seasons[2]['episodes'][] = array_replace($seasons[1]['episodes'][1], [
        'id' => 930003, 'season_number' => 2, 'episode_number' => 3,
    ]);
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $copy = episodeOf($show, 2, 3);
    app(MarkWatched::class)->execute(User::factory()->create(), $old, WatchedAt::releaseDate());
    array_pop($seasons[1]['episodes']);
    Cache::flush();
    Event::listen(EpisodeCopiesFound::class, function () use ($copy): void {
        expect($copy->fresh())->toBeNull();
        throw new RuntimeException('Interrupted refresh');
    });

    expect(fn () => app(TitleStore::class)->refresh($show, 'en'))->toThrow(RuntimeException::class, 'Interrupted refresh');
    expect($old->refresh()->provider_ref)->toBe('1399:1:2')
        ->and($old->gone_at)->toBeNull()
        ->and($copy->refresh()->provider_ref)->toBe('1399:2:3')
        ->and(Play::query()->sole()->media_item_id)->toBe($old->id);
});

test('an older library follows a reissued episode while a different story takes the old number', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $old->update(['source_id' => null]);
    app(MarkWatched::class)->execute(User::factory()->create(), $old, WatchedAt::releaseDate());
    $seasons[2]['episodes'][] = array_replace($seasons[1]['episodes'][1], [
        'id' => 930003, 'season_number' => 2, 'episode_number' => 3,
    ]);
    $seasons[1]['episodes'][1]['name'] = 'A different story';
    $seasons[1]['episodes'][1]['id'] = 930004;
    Cache::flush();
    app(TitleStore::class)->refresh($show, 'en');

    expect($old->refresh()->provider_ref)->toBe('1399:2:3')
        ->and($old->source_id)->toBe('930003')
        ->and(episodeOf($show, 1, 2)->plays()->exists())->toBeFalse()
        ->and(Play::query()->sole()->media_item_id)->toBe($old->id);
});

test('a tie on either side keeps history in the archive', function (bool $twoOld) {
    $seasons = tmdbShowSeasons();
    $copy = array_replace($seasons[1]['episodes'][1], ['episode_number' => 3, 'id' => 930003]);
    if ($twoOld) {
        $seasons[1]['episodes'][] = $copy;
    }
    $show = changingShow($seasons);
    $viewer = User::factory()->create();
    $watch = app(MarkWatched::class);
    $watch->execute($viewer, seasonOf($show, 1), WatchedAt::releaseDate());
    $seasons[1]['episodes'] = [$seasons[1]['episodes'][0]];
    $seasons[2]['episodes'][] = array_replace($copy, ['id' => 940003, 'season_number' => 2]);
    if (! $twoOld) {
        $seasons[0]['episodes'][] = array_replace($copy, ['season_number' => 0]);
    }
    Cache::flush();
    app(TitleStore::class)->refresh($show, 'en');

    expect(seasonOf($show, 1)->children()->whereNotNull('gone_at')->count())->toBe($twoOld ? 2 : 1)
        ->and(episodeOf($show, 2, 3)->plays()->exists())->toBeFalse();
})->with(['two originals' => true, 'two replacements' => false]);

test('a season with an empty answer cannot break a tie between two replacements', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    app(MarkWatched::class)->execute(User::factory()->create(), $old, WatchedAt::releaseDate());
    $copy = array_pop($seasons[1]['episodes']);
    foreach ([0, 2] as $number) {
        $seasons[$number]['episodes'][] = array_replace($copy, [
            'id' => 930003 + $number, 'season_number' => $number, 'episode_number' => 3,
        ]);
    }
    Cache::flush();
    $store = app(TitleStore::class);
    $store->refresh($show, 'en');
    expect($old->refresh()->gone_at)->not->toBeNull();

    $seasons[2]['episodes'] = [];
    Cache::flush();
    $store->refresh($show, 'en');

    expect($old->refresh()->gone_at)->not->toBeNull()
        ->and(episodeOf($show, 2, 3)->gone_at)->toBeNull()
        ->and(episodeOf($show, 0, 3)->plays()->exists())->toBeFalse();
});
