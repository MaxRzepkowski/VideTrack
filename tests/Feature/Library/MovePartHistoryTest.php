<?php

use App\Actions\Library\CreateList;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\MovePartHistory;
use App\Actions\Library\SetFavorite;
use App\Actions\Library\StartRewatch;
use App\Actions\Media\BuildArchivedTitles;
use App\Library\WatchedAt;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\Rating;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/** @return array{MediaItem, MediaItem, MediaItem} */
function archivedPair(User $user): array
{
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-02'], 0 => ['2020-01-01']]);
    $old = episodeOf($show, 1, 1);
    $target = episodeOf($show, 0, 1);
    app(MarkWatched::class)->execute($user, $old, WatchedAt::releaseDate());
    $old->update(['title' => 'The Crossing', 'gone_at' => now(), 'provider_ref' => 'archived-'.$old->id]);
    $target->update(['title' => 'The crossing!']);
    refreshTitle($show);

    return [$show, $old, $target];
}

test('the archive shows only personal holdings and suggests a unique match even in specials', function () {
    $user = User::factory()->create();
    [$show, $old, $target] = archivedPair($user);
    $other = User::factory()->create();
    archivedPair($other);
    Rating::factory()->create(['user_id' => $other->id, 'media_item_id' => $target->id, 'rating' => 6]);

    $this->actingAs($user)->get(route('library.archived'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('titles', 0)->has('parts', 1)
            ->where('parts.0.media.ref', $old->provider_ref)
            ->where('parts.0.media.extra.showTitle', $show->title)
            ->where('parts.0.suggestedId', $target->id)
            ->has('choices', 1)
            ->has("choices.show:{$show->provider_ref}", 2)
            ->where("choices.show:{$show->provider_ref}.0.id", $target->id)
            ->where("userStates.episode:{$old->provider_ref}.plays", 1));
});

test('two matches leave the choice open and a separately held season gets a card', function () {
    $user = User::factory()->create();
    [$show, $old] = archivedPair($user);
    episodeOf($show, 1, 2)->update(['release_date' => $old->release_date, 'title' => $old->title]);
    $season = MediaItem::factory()->season($show, 3)->create(['gone_at' => now()]);
    Rating::factory()->create(['user_id' => $user->id, 'media_item_id' => $season->id, 'rating' => 6]);
    refreshTitle($show);
    $archive = app(BuildArchivedTitles::class)->execute($user);

    expect($archive['parts'])->toHaveCount(2)
        ->and(array_column($archive['parts'], 'suggestedId'))->toBe([null, null])
        ->and($archive['choices']['show:'.$show->provider_ref])->toHaveCount(2);
});

test('loading several archived episodes and their choices keeps a fixed query count', function () {
    $user = User::factory()->create();
    archivedPair($user);
    $load = fn () => app(BuildArchivedTitles::class)->execute($user);
    $one = queriesRunBy($load);
    archivedPair($user);
    expectSameQueries($one, queriesRunBy($load));
});

test('moving an episode keeps both plays, their cycles and only the destination rating on a conflict', function () {
    $user = User::factory()->create();
    [$show, $old, $target] = archivedPair($user);
    $other = User::factory()->create();
    $oldPlay = $user->plays()->sole();
    app(StartRewatch::class)->execute($user, $show);
    app(MarkWatched::class)->execute($user, $target, WatchedAt::now());
    $rewatch = $user->plays()->where('media_item_id', $target->id)->sole();
    Rating::factory()->create(['user_id' => $other->id, 'media_item_id' => $old->id, 'rating' => 5]);
    app(SetFavorite::class)->execute($other, $old, true);
    ListItem::factory()->create(['list_id' => $other->watchlist()->id, 'media_item_id' => $old->id, 'position' => 1]);
    foreach ([$old, $target] as $idx => $item) {
        Rating::factory()->create(['user_id' => $user->id, 'media_item_id' => $item->id, 'rating' => $idx + 7]);
        app(SetFavorite::class)->execute($user, $item, true);
        ListItem::factory()->create(['list_id' => $user->watchlist()->id, 'media_item_id' => $item->id, 'position' => $idx + 1]);
    }
    $list = app(CreateList::class)->execute($user, 'To revisit');
    ListItem::factory()->create(['list_id' => $list->id, 'media_item_id' => $old->id, 'position' => 1]);

    Sanctum::actingAs($user, ['read', 'write']);
    $archive = $this->getJson(route('api.v1.library.archived'))->assertOk()->assertJsonCount(1, 'data');
    $entry = $archive->json('data.0');
    $choice = $archive->json('meta.choices.show:'.$entry['media']['extra']['removedFromShow'].'.0');
    expect($entry['suggestedId'])->toBe($choice['id']);
    $url = route('api.v1.media.history.moves.store', ['type' => $entry['media']['type'], 'ref' => $entry['media']['ref']]);
    $body = ['target_id' => $choice['id'], 'target_ref' => $choice['ref']];
    $this->postJson($url, $body)->assertOk()
        ->assertJsonPath('data.ref', $target->provider_ref)
        ->assertJsonPath("states.episode:{$target->provider_ref}.rating", 8)
        ->assertJsonPath("states.episode:{$old->provider_ref}.rating", null);
    $this->postJson($url, $body)->assertUnprocessable();
    expect($user->plays()->where('media_item_id', $target->id)->count())->toBe(2)
        ->and($oldPlay->fresh()->watch_cycle_id)->toBeNull()
        ->and($oldPlay->fresh()->watched_at->equalTo($oldPlay->watched_at))->toBeTrue()
        ->and($rewatch->watch_cycle_id)->not->toBeNull()
        ->and($rewatch->fresh()->watch_cycle_id)->toBe($rewatch->watch_cycle_id)
        ->and($user->favorites()->sole()->media_item_id)->toBe($target->id)
        ->and($user->ratings()->sole()->rating)->toBe(8)
        ->and($list->items()->sole()->media_item_id)->toBe($target->id)
        ->and($user->watchlist()->items()->sole()->position)->toBe(2)
        ->and($other->ratings()->sole()->media_item_id)->toBe($old->id)
        ->and($other->favorites()->sole()->media_item_id)->toBe($old->id)
        ->and($other->watchlist()->items()->sole()->media_item_id)->toBe($old->id)
        ->and(app(BuildArchivedTitles::class)->execute($user)['parts'])->toBeEmpty()
        ->and(app(BuildArchivedTitles::class)->execute($other)['parts'])->toHaveCount(1);
});

test('a move to an unmarked episode carries over the rating and favorite', function () {
    $user = User::factory()->create();
    [, $old, $target] = archivedPair($user);
    Rating::factory()->create(['user_id' => $user->id, 'media_item_id' => $old->id, 'rating' => 7]);
    app(SetFavorite::class)->execute($user, $old, true);
    app(MovePartHistory::class)->execute($user, $old, $target->id, $target->provider_ref);

    expect($user->ratings()->sole()->media_item_id)->toBe($target->id)
        ->and($user->favorites()->sole()->media_item_id)->toBe($target->id);
});

test('the archive refuses another show, a stale address, a withdrawn target or another viewer', function () {
    $user = User::factory()->create();
    [$show, $old, $target] = archivedPair($user);
    $foreign = episodeOf(makeShowTree([1 => ['2020-01-01']]), 1, 1);
    $url = route('ui.media.history.moves.store', ['type' => 'episode', 'ref' => $old->provider_ref]);
    $body = ['target_id' => $target->id, 'target_ref' => $target->provider_ref];
    $this->actingAs(User::factory()->create())->postJson($url, $body)->assertUnprocessable();
    $this->actingAs($user)->postJson($url, [])->assertJsonValidationErrors(['target_ref', 'target_id']);
    $this->postJson($url, ['target_id' => $foreign->id, 'target_ref' => $foreign->provider_ref])->assertUnprocessable();
    $this->postJson($url, ['target_id' => $old->id, 'target_ref' => $old->provider_ref])->assertUnprocessable();
    $target->update(['provider_ref' => 'renumbered']);
    $this->postJson($url, $body)->assertUnprocessable();
    $target->update(['provider_ref' => $body['target_ref'], 'gone_at' => now()]);
    refreshTitle($show);
    $this->postJson($url, $body)->assertUnprocessable();
    expect($user->plays()->sole()->media_item_id)->toBe($old->id);
});

test('a failure changing the last list rolls back every earlier change', function () {
    $user = User::factory()->create();
    [, $old, $target] = archivedPair($user);
    Rating::factory()->create(['user_id' => $user->id, 'media_item_id' => $old->id, 'rating' => 7]);
    ListItem::factory()->create(['list_id' => $user->watchlist()->id, 'media_item_id' => $old->id, 'position' => 1]);
    DB::statement("CREATE TRIGGER refuse_list_move BEFORE UPDATE ON list_items BEGIN SELECT RAISE(ABORT, 'list unavailable'); END");

    expect(fn () => app(MovePartHistory::class)->execute($user, $old, $target->id, $target->provider_ref))
        ->toThrow(QueryException::class, 'list unavailable');
    expect($user->plays()->sole()->media_item_id)->toBe($old->id)
        ->and($user->ratings()->sole()->media_item_id)->toBe($old->id)
        ->and($user->watchlist()->items()->sole()->media_item_id)->toBe($old->id);
});
