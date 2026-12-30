<?php

use App\Actions\Library\MarkWatched;
use App\Catalog\Data\LocalizedTitle;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('the palette, list and history find the same translated title by either name', function (string $title, string $query) {
    $user = User::factory()->create(['locale' => 'pl']);
    $list = MediaList::factory()->for($user)->create();
    $movie = MediaItem::factory()->movie()->create(['title' => 'Teddy Bear', 'localized_titles' => ['pl' => new LocalizedTitle($title)]]);
    placeOnList($list, ['media_item_id' => $movie->id]);
    app(MarkWatched::class)->execute($user, $movie, WatchedAt::now());
    $this->actingAs($user);
    foreach (['Teddy', $query] as $term) {
        $this->getJson(route('palette', ['q' => $term]))->assertOk()->assertJsonPath('results.0.title', $title);
        $this->get(listPage($list).'?'.http_build_query(['q' => $term]))
            ->assertInertia(fn (Assert $page) => $page->where('items.0.media.title', $title));
        $this->get(route('users.history', ['user' => $user->username, 'q' => $term]))
            ->assertInertia(fn (Assert $page) => $page->where('entries.0.media.title', $title));
    }
})->with([
    ['Miś', 'MIŚ'],
    ['Солярис', 'солярис'],
    ['ゴジラ', "コ\u{3099}シ\u{3099}ラ"],
]);

test('flat and grouped history use the localized alphabet, including ties on completion and date', function (bool $grouped) {
    $user = User::factory()->create(['locale' => 'pl']);
    foreach (['Zorro' => 'A', 'Łowca' => 'Z', 'Mumia' => 'M'] as $name => $source) {
        $item = $grouped ? makeShowTree([1 => ['2025-01-02']]) : MediaItem::factory()->movie()->create();
        $item->update(['title' => $source, 'localized_titles' => ['pl' => new LocalizedTitle($name)]]);
        app(MarkWatched::class)->execute($user, $grouped ? episodeOf($item, 1, 1) : $item, WatchedAt::now());
    }
    $params = ['user' => $user->username, 'group' => 'grid', 'type' => $grouped ? 'show' : 'movie', 'dir' => 'asc'];
    foreach (['title', 'completions'] as $sort) {
        $this->actingAs($user)->get(route('users.history', $params + ['sort' => $sort]))
            ->assertInertia(fn (Assert $page) => $page->where('filters.sort', $sort)
                ->where('entries.0.media.title', 'Łowca')->where('entries.1.media.title', 'Mumia')->where('entries.2.media.title', 'Zorro'));
    }
})->with([false, true]);
