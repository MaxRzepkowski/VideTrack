<?php

use App\Catalog\Creators\CreatorKind;
use App\Library\Events\ListItemAdded;
use App\Models\Company;
use App\Models\ListItem;
use App\Models\MediaItem;
use App\Models\MediaList;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

test('adding a title again keeps a list chosen in another tab between requests', function () {
    $user = User::factory()->create();
    [$kept, $added, $other] = MediaList::factory()->for($user)->count(3)->create()->all();
    $movie = MediaItem::factory()->movie()->create();
    ListItem::factory()->for($kept, 'list')->for($movie)->create();
    $url = route('ui.media.lists.attach', ['type' => $movie->type, 'ref' => $movie->provider_ref, 'list' => $added]);
    Event::fake([ListItemAdded::class]);

    $this->actingAs($user)->putJson($url)->assertOk()
        ->assertJsonPathCanonicalizing('data.state.listIds', [$kept->id, $added->id]);

    ListItem::factory()->for($other, 'list')->for($movie)->create();
    $ids = [$kept->id, $added->id, $other->id];
    $this->putJson($url)->assertOk()
        ->assertJsonPathCanonicalizing("states.movie:{$movie->provider_ref}.listIds", $ids);

    expect(ListItem::query()->where('media_item_id', $movie->id)->pluck('list_id')->all())->toEqualCanonicalizing($ids);
    Event::assertDispatchedTimes(ListItemAdded::class, 1);
});

test('adding a creator to one list keeps earlier choices and those made before a retry', function (CreatorKind $kind, string $route) {
    $user = apiUser();
    [$kept, $added, $other] = MediaList::factory()->for($user)->count(3)->create()->all();
    $creator = $kind === CreatorKind::Person ? Person::factory()->create() : Company::factory()->create(['kind' => $kind->value]);
    $column = ListItem::creatorColumn($kind);
    $entry = ['media_item_id' => null, $column => $creator->id];
    ListItem::factory()->for($kept, 'list')->create($entry);
    $url = route($route, ['provider' => $creator->provider, 'ref' => $creator->provider_ref, 'list' => $added]);
    $state = "creatorStates.{$kind->value}:{$creator->provider}:{$creator->provider_ref}";
    Event::fake([ListItemAdded::class]);

    $this->putJson($url)->assertOk()
        ->assertJsonPathCanonicalizing('data.listIds', [$kept->id, $added->id])
        ->assertJsonPath("{$state}.followed", false);

    ListItem::factory()->for($other, 'list')->create($entry);
    $ids = [$kept->id, $added->id, $other->id];
    $this->putJson($url)->assertOk()
        ->assertJsonPathCanonicalizing('data.listIds', $ids)
        ->assertJsonPathCanonicalizing("{$state}.listIds", $ids);

    expect(ListItem::query()->where($column, $creator->id)->pluck('list_id')->all())->toEqualCanonicalizing($ids);
    Event::assertDispatchedTimes(ListItemAdded::class, 1);
})->with([
    'person' => [CreatorKind::Person, 'api.v1.people.lists.attach'],
    'studio' => [CreatorKind::Company, 'api.v1.companies.lists.attach'],
    'network' => [CreatorKind::Network, 'api.v1.networks.lists.attach'],
]);

test('a creator is fetched only for a custom list the caller can edit', function () {
    Http::fake();
    $user = apiUser();
    $at = ['provider' => 'tmdb', 'ref' => '6384'];
    $theirs = MediaList::factory()->create();

    $this->putJson(route('api.v1.people.lists.attach', [...$at, 'list' => $theirs]))->assertNotFound();
    $this->putJson(route('api.v1.people.lists.attach', [...$at, 'list' => $user->watchlist()]))->assertForbidden();
    $owned = MediaList::factory()->for(apiUser(['read']))->create();
    $this->putJson(route('api.v1.people.lists.attach', [...$at, 'list' => $owned]))->assertForbidden();

    Http::assertNothingSent();
    expect(ListItem::query()->exists())->toBeFalse();
});

test('a list stays available for another try when the catalog cannot find a person', function () {
    Http::fake(['*/person/6384*' => Http::sequence()->push([], 404)->push(jsonFixture('tmdb/person'))]);
    $this->actingAs(User::factory()->create());
    $id = $this->postJson(route('ui.lists.store'), ['title' => 'Cast'])->assertCreated()->json('data.id');
    $url = route('ui.people.lists.attach', ['provider' => 'tmdb', 'ref' => '6384', 'list' => $id]);

    $this->putJson($url)->assertNotFound();
    expect(MediaList::findOrFail($id)->items()->count())->toBe(0);

    $this->putJson($url)->assertOk()->assertJsonPath('creatorStates.person:tmdb:6384.listIds', [$id]);
    expect(MediaList::findOrFail($id)->items()->sole()->person_id)->toBe(Person::query()->sole()->id);
});
