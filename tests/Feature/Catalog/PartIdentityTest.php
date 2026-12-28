<?php

use App\Actions\Library\MarkWatched;
use App\Catalog\ExternalIdSource;
use App\Catalog\ProviderException;
use App\Catalog\TitleStore;
use App\Library\WatchedAt;
use App\Models\ExternalIdMapping;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\Rating;
use App\Models\User;
use App\Tracking\MetadataChanges;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** @param  array<int, array<string, mixed>>  $seasons */
function changingShow(array &$seasons): MediaItem
{
    Http::fake(providerDictionaryFakes());
    Http::fake(function (Request $request) use (&$seasons) {
        if (preg_match('#/tv/1399/season/(\d+)#', $request->url(), $match)) {
            return Http::response($seasons[(int) $match[1]]);
        }

        $show = jsonFixture('tmdb/tv');
        $show['seasons'] = array_values($seasons);

        return tmdbShowAnswer($show, $seasons)($request);
    });

    return app(TitleStore::class)->persist('show', '1399', 'en');
}

test('episode numbers can trade places without exchanging history or external links', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $first = episodeOf($show, 1, 1);
    $second = episodeOf($show, 1, 2);
    $user = User::factory()->create();
    app(MarkWatched::class)->execute($user, $first, WatchedAt::at(CarbonImmutable::now()));
    $rating = Rating::factory()->for($user)->for($first, 'mediaItem')->create();
    $listed = ListItem::factory()->for($first, 'mediaItem')->create();
    $link = ExternalIdMapping::factory()->forItem($first, ExternalIdSource::Tvdb, '101')->create();
    $other = ExternalIdMapping::factory()->forItem($second, ExternalIdSource::Tvdb, '102')->create();
    $seasons[1]['episodes'][0]['episode_number'] = 2;
    $seasons[1]['episodes'][1]['episode_number'] = 1;
    Cache::flush();

    app(TitleStore::class)->refresh($show, 'en');

    expect(episodeOf($show, 1, 1)->id)->toBe($second->id)
        ->and(episodeOf($show, 1, 2)->id)->toBe($first->id)
        ->and(Play::query()->sole()->mediaItem->title)->toBe($first->title)
        ->and($rating->refresh()->media_item_id)->toBe($first->id)
        ->and($listed->refresh()->media_item_id)->toBe($first->id)
        ->and($link->refresh()->provider_ref)->toBe('1399:1:2')
        ->and($other->refresh()->provider_ref)->toBe('1399:1:1');
});

test('a season moving to a higher number takes its episodes without announcing a new season', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $season = seasonOf($show, 2);
    $episode = episodeOf($show, 2, 1);
    $changes = app(MetadataChanges::class);
    $before = $changes->snapshot($show);
    $seasons[3] = array_replace($seasons[2], ['season_number' => 3, 'name' => 'Season 3']);
    unset($seasons[2]);
    Cache::flush();

    app(TitleStore::class)->refresh($show, 'en');

    expect($season->refresh()->provider_ref)->toBe('1399:3')
        ->and($episode->refresh()->provider_ref)->toBe('1399:3:1')
        ->and($episode->parent_id)->toBe($season->id)
        ->and($changes->diff($show->refresh(), $before))->toBeEmpty();
});

test('an episode can change seasons while a new episode takes its position', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $episode = episodeOf($show, 1, 2);
    app(MarkWatched::class)->execute(User::factory()->create(), $episode, WatchedAt::at(CarbonImmutable::now()));
    $seasons[2]['episodes'][] = array_replace($seasons[1]['episodes'][1], ['episode_number' => 3, 'season_number' => 2]);
    $seasons[1]['episodes'][1]['id'] = 99003;
    $seasons[1]['episodes'][1]['name'] = 'Replacement';
    Cache::flush();

    $moved = app(TitleStore::class)->persist('episode', '1399:2:3', 'en');

    expect($moved->id)->toBe($episode->id)
        ->and($moved->parent_id)->toBe(seasonOf($show, 2)->id)
        ->and(Play::query()->sole()->mediaItem->title)->toBe($episode->title)
        ->and(episodeOf($show, 1, 2)->title)->toBe('Replacement')
        ->and(episodeOf($show, 1, 2)->id)->not->toBe($episode->id);
});

test('an incomplete replacement cannot take the old episode history on the next refresh', function (bool $legacy) {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 1);
    $link = ExternalIdMapping::factory()->forItem($old, ExternalIdSource::Tvdb, '123')->create();
    app(MarkWatched::class)->execute(User::factory()->create(), $old, WatchedAt::at(CarbonImmutable::now()));

    if ($legacy) {
        $old->update(['source_id' => null]);
    }

    $seasons[1]['episodes'][0]['name'] = 'Replacement';
    foreach ([null, 99004] as $id) {
        $seasons[1]['episodes'][0]['id'] = $id;
        Cache::flush();
        app(TitleStore::class)->refresh($show, 'en');
    }

    $current = app(TitleStore::class)->stored('episode', '1399:1:1');
    expect($current?->id)->not->toBe($old->id)
        ->and($current?->source_id)->toBe('99004')
        ->and(Play::query()->sole()->mediaItem->title)->toBe($old->title)
        ->and($old->refresh()->gone_at)->not->toBeNull()
        ->and($link->fresh())->toBeNull();
})->with(['older library' => true, 'known id' => false]);

test('a moved season with no episode listing keeps its episodes at their new refs', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 2, 1);
    $seasons[3] = array_replace($seasons[2], ['season_number' => 3, 'episodes' => []]);
    unset($seasons[2]);
    Cache::flush();

    app(TitleStore::class)->refresh($show, 'en');

    expect($old->refresh()->provider_ref)->toBe('1399:3:1')
        ->and($old->gone_at)->toBeNull();
});

test('a withdrawn episode is skipped by a second viewer and reclaimed by id when it returns', function () {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 2);
    $first = User::factory()->create();
    $second = User::factory()->create();
    $watch = app(MarkWatched::class);
    $when = WatchedAt::at(CarbonImmutable::now());
    $watch->execute($first, $old, $when);
    $withdrawn = array_pop($seasons[1]['episodes']);
    Cache::flush();

    app(TitleStore::class)->refresh($show, 'en');
    expect($watch->execute($second, seasonOf($show, 1), $when))->toBe(1)
        ->and(Play::query()->where('user_id', $second->id)->sole()->media_item_id)->toBe(episodeOf($show, 1, 1)->id)
        ->and($old->refresh()->gone_at)->not->toBeNull();

    $seasons[2]['episodes'][] = array_replace($withdrawn, ['season_number' => 2, 'episode_number' => 3]);
    Cache::flush();
    app(TitleStore::class)->refresh($show, 'en');

    expect($old->refresh()->gone_at)->toBeNull()
        ->and($old->provider_ref)->toBe('1399:2:3')
        ->and(Play::query()->where('user_id', $first->id)->sole()->media_item_id)->toBe($old->id);
});

test('conflicting identities cannot partially update the tree', function (string $field) {
    $seasons = tmdbShowSeasons();
    $show = changingShow($seasons);
    $old = episodeOf($show, 1, 1);
    $seasons[1]['episodes'][0]['name'] = 'Edited';
    $seasons[1]['episodes'][1][$field] = $seasons[1]['episodes'][0][$field];
    Cache::flush();

    expect(fn () => app(TitleStore::class)->refresh($show, 'en'))->toThrow(ProviderException::class);
    expect($old->fresh()->title)->toBe($old->title);
})->with(['one id at two positions' => 'id', 'two ids at one position' => 'episode_number']);
