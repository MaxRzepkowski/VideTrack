<?php

use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Actions\Media\BuildListPage;
use App\Catalog\Data\LocalizedTitle;
use App\Library\WatchedAt;
use App\Models\Company;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\Person;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The titles of a list's page as the viewer browses it.
 *
 * @param  array<string, mixed>  $query
 * @return list<string>
 */
function browsedTitles(User $viewer, MediaList $list, array $query = []): array
{
    $page = test()->actingAs($viewer)->get(listPage($list).'?'.http_build_query($query))->viewData('page');

    return array_map(fn (array $item): string => $item['media']['title'], json_decode((string) json_encode($page['props']['items']), true));
}

beforeEach(function () {
    $this->viewer = User::factory()->create();
    $this->list = MediaList::factory()->for($this->viewer)->create();
});

test('the list reads in its manual order, or backwards', function () {
    foreach (['Contact', 'Alien', 'Brazil'] as $title) {
        placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => $title])->id]);
    }

    expect(browsedTitles($this->viewer, $this->list))->toBe(['Contact', 'Alien', 'Brazil'])
        ->and(browsedTitles($this->viewer, $this->list, ['sort' => 'order', 'dir' => 'desc']))->toBe(['Brazil', 'Alien', 'Contact']);
});

test('an axis a position has no value on sinks it, whichever way the rest runs', function () {
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Alien', 'release_date' => '1979-05-25', 'community_rating' => 8.5])->id]);
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Brazil', 'release_date' => null, 'community_rating' => null])->id]);
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Contact', 'release_date' => '1997-07-11', 'community_rating' => 7.5])->id]);
    placeOnList($this->list, ['person_id' => Person::factory()->create(['name' => 'Ridley Scott'])->id]);

    expect(browsedTitles($this->viewer, $this->list, ['sort' => 'release', 'dir' => 'asc']))->toBe(['Alien', 'Contact', 'Brazil', 'Ridley Scott'])
        ->and(browsedTitles($this->viewer, $this->list, ['sort' => 'release', 'dir' => 'desc']))->toBe(['Contact', 'Alien', 'Brazil', 'Ridley Scott'])
        ->and(browsedTitles($this->viewer, $this->list, ['sort' => 'community']))->toBe(['Alien', 'Contact', 'Brazil', 'Ridley Scott']);
});

test('the list sorts by the day added, by name with people among the titles, and by the viewer\'s own rating', function () {
    $alien = MediaItem::factory()->movie()->create(['title' => 'Alien']);
    $brazil = MediaItem::factory()->movie()->create(['title' => 'Brazil']);
    placeOnList($this->list, ['media_item_id' => $alien->id, 'created_at' => CarbonImmutable::parse('2026-01-02')]);
    placeOnList($this->list, ['media_item_id' => $brazil->id, 'created_at' => CarbonImmutable::parse('2026-01-01')]);
    placeOnList($this->list, ['company_id' => Company::factory()->create(['name' => 'Amblin'])->id, 'created_at' => CarbonImmutable::parse('2026-01-03')]);
    app(RateItem::class)->execute($this->viewer, $brazil, 9);

    expect(browsedTitles($this->viewer, $this->list, ['sort' => 'added', 'dir' => 'asc']))->toBe(['Brazil', 'Alien', 'Amblin'])
        ->and(browsedTitles($this->viewer, $this->list, ['sort' => 'az']))->toBe(['Alien', 'Amblin', 'Brazil'])
        ->and(browsedTitles($this->viewer, $this->list, ['sort' => 'rating']))->toBe(['Brazil', 'Alien', 'Amblin']);
});

test('the search finds a title, an episode by its show\'s name and a person by theirs', function () {
    $show = makeShowTree([1 => ['2020-01-01']]);
    $show->update(['title' => 'Alien: Earth']);
    $episode = MediaItem::query()->where('type', 'episode')->firstOrFail();
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Aliens'])->id]);
    placeOnList($this->list, ['media_item_id' => $episode->id]);
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Heat'])->id]);
    placeOnList($this->list, ['person_id' => Person::factory()->create(['name' => 'Sigourney Weaver'])->id]);

    expect(browsedTitles($this->viewer, $this->list, ['q' => 'alien']))->toBe(['Aliens', $episode->title])
        ->and(browsedTitles($this->viewer, $this->list, ['q' => 'weaver']))->toBe(['Sigourney Weaver']);
});

test('the panel narrows by type, genre and the day the position was added', function () {
    $drama = MediaItem::factory()->movie()->create(['title' => 'Drama film', 'metadata' => ['genres' => ['Drama']]]);
    $comedy = MediaItem::factory()->show()->create(['title' => 'Comedy show', 'metadata' => ['genres' => ['Comedy']]]);
    placeOnList($this->list, ['media_item_id' => $drama->id, 'created_at' => CarbonImmutable::parse('2026-03-01 10:00')]);
    placeOnList($this->list, ['media_item_id' => $comedy->id, 'created_at' => CarbonImmutable::parse('2026-03-05 10:00')]);
    placeOnList($this->list, ['person_id' => Person::factory()->create(['name' => 'Someone'])->id, 'created_at' => CarbonImmutable::parse('2026-03-01 10:00')]);

    expect(browsedTitles($this->viewer, $this->list, ['type' => 'show']))->toBe(['Comedy show'])
        ->and(browsedTitles($this->viewer, $this->list, ['type' => 'person']))->toBe(['Someone'])
        ->and(browsedTitles($this->viewer, $this->list, ['genre' => 'Drama']))->toBe(['Drama film'])
        ->and(browsedTitles($this->viewer, $this->list, ['from' => '2026-03-02']))->toBe(['Comedy show'])
        ->and(browsedTitles($this->viewer, $this->list, ['to' => '2026-02-28']))->toBe([])
        ->and(browsedTitles($this->viewer, $this->list, ['from' => '2026-03-01', 'to' => '2026-03-01']))->toBe(['Drama film', 'Someone']);
});

test('the hide toggles leave out what the viewer rated or completed, and never a person', function () {
    $rated = MediaItem::factory()->movie()->create(['title' => 'Rated']);
    $seen = MediaItem::factory()->movie()->create(['title' => 'Seen']);
    placeOnList($this->list, ['media_item_id' => $rated->id]);
    placeOnList($this->list, ['media_item_id' => $seen->id]);
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Untouched'])->id]);
    placeOnList($this->list, ['person_id' => Person::factory()->create(['name' => 'Someone'])->id]);
    app(RateItem::class)->execute($this->viewer, $rated, 8);
    app(MarkWatched::class)->execute($this->viewer, $seen, WatchedAt::at(CarbonImmutable::now()));

    expect(browsedTitles($this->viewer, $this->list, ['hide_rated' => 1]))->toBe(['Seen', 'Untouched', 'Someone'])
        ->and(browsedTitles($this->viewer, $this->list, ['hide_completed' => 1]))->toBe(['Rated', 'Untouched', 'Someone'])
        ->and(browsedTitles($this->viewer, $this->list, ['hide_rated' => 1, 'hide_completed' => 1]))->toBe(['Untouched', 'Someone']);
});

test('rearranging shows the manual order with nothing hidden, and keeps the controls for when it ends', function () {
    foreach (['Contact', 'Alien'] as $title) {
        placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => $title])->id]);
    }

    $query = ['edit' => 1, 'q' => 'alien', 'sort' => 'az'];

    expect(browsedTitles($this->viewer, $this->list, $query))->toBe(['Contact', 'Alien']);

    $this->actingAs($this->viewer)->get(listPage($this->list).'?'.http_build_query($query))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.editing', true)
            ->where('filters.q', 'alien')
            ->where('filters.sort', 'az'));
});

test('a page holds its share of the list, says where it stands, and offers what the whole list holds', function () {
    $perPage = BuildListPage::PER_PAGE;

    foreach (range(1, $perPage + 2) as $number) {
        placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => "Film {$number}", 'metadata' => ['genres' => $number === $perPage + 2 ? ['Western'] : ['Drama']]])->id]);
    }

    placeOnList($this->list, ['person_id' => Person::factory()->create(['name' => 'Someone'])->id]);

    $this->actingAs($this->viewer)->get(listPage($this->list).'?page=2')
        ->assertInertia(fn (Assert $page) => $page
            ->count('items', 3)
            ->where('items.0.media.title', 'Film '.($perPage + 1))
            ->where('pagination', ['currentPage' => 2, 'totalPages' => 2, 'total' => $perPage + 3])
            ->where('offset', $perPage)
            ->where('itemCount', $perPage + 3)
            ->where('typeOptions', ['movie', 'person'])
            ->where('genreOptions', ['Drama', 'Western']));
});

test('a stale or hand-edited address falls back instead of failing the page, past the end to the last page', function () {
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => 'Alien'])->id]);

    expect(browsedTitles($this->viewer, $this->list, ['sort' => 'nonsense', 'type' => 'nonsense', 'from' => 'yesterday', 'page' => 9]))->toBe(['Alien']);

    $this->actingAs($this->viewer)->get(listPage($this->list).'?sort=nonsense&type=nonsense&from=yesterday')
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'order')
            ->where('filters.type', null)
            ->where('filters.from', null)
            ->count('items', 1));
});

test('mixed cards follow the viewer alphabet across pages in either direction', function () {
    $this->viewer->update(['locale' => 'pl']);
    $padding = array_map(fn (int $n): string => sprintf('Film %02d', $n), range(1, BuildListPage::PER_PAGE - 2));
    foreach ([...$padding, 'Mumia'] as $title) {
        placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => $title])->id]);
    }
    $movie = MediaItem::factory()->movie()->create(['title' => 'Hunter', 'localized_titles' => ['pl' => new LocalizedTitle('Łowca')]]);
    placeOnList($this->list, ['media_item_id' => $movie->id]);
    placeOnList($this->list, ['person_id' => Person::factory()->create(['name' => 'Lato'])->id]);
    placeOnList($this->list, ['company_id' => Company::factory()->create(['name' => 'Zorro'])->id]);

    $ordered = [...$padding, 'Lato', 'Łowca', 'Mumia', 'Zorro'];
    foreach (['asc' => $ordered, 'desc' => array_reverse($ordered)] as $dir => $expected) {
        foreach (array_chunk($expected, BuildListPage::PER_PAGE) as $index => $page) {
            expect(browsedTitles($this->viewer, $this->list, ['sort' => 'az', 'dir' => $dir, 'page' => $index + 1]))->toBe($page);
        }
    }
});

test('translated show, season and episode names all find a listed episode', function () {
    $this->viewer->update(['locale' => 'pl']);
    $show = makeShowTree([1 => ['2025-01-02']]);
    $episode = episodeOf($show, 1, 1);
    $show->update(['title' => 'Teddy', 'localized_titles' => ['pl' => new LocalizedTitle('Miś')]]);
    $show->children()->sole()->update(['localized_titles' => ['pl' => new LocalizedTitle('Солярис')]]);
    $episode->update(['localized_titles' => ['en' => new LocalizedTitle('ゴジラ 100%_')]]);
    placeOnList($this->list, ['media_item_id' => $episode->id]);
    placeOnList($this->list, ['media_item_id' => MediaItem::factory()->movie()->create(['title' => '100xx'])->id]);

    foreach (['MIŚ', 'teddy', 'солярис', "コ\u{3099}シ\u{3099}ラ", '100%_', '_', '%'] as $term) {
        expect(browsedTitles($this->viewer, $this->list, ['q' => $term, 'sort' => 'az']))->toBe(['ゴジラ 100%_']);
    }
});
