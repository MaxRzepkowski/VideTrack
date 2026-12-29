<?php

use App\Catalog\ProviderException;
use App\Catalog\Providers\ComicVine\ComicVineCharacters;
use App\Catalog\Providers\ComicVine\ComicVineProvider;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

test('a single character response supplies the profile, linked credits and every page of appearances', function () {
    enableComicsModule();
    $size = ComicVineCharacters::PAGE_SIZE;
    $credits = array_map(fn (int $id) => ['id' => $id, 'name' => 'Part '.$id], range(1, $size));
    $row = [
        'id' => 7, 'name' => 'Echo', 'real_name' => 'Fox', 'aliases' => "Sound\nWave\nSound",
        'creators' => [['name' => 'A']], 'origin' => ['name' => 'Human'], 'publisher' => ['name' => 'Press'],
        'issue_credits' => [...$credits, $credits[0], ['id' => 0], ['id' => 900, 'name' => null]],
        'first_appeared_in_issue' => ['id' => 900, 'issue_number' => '0'],
        'powers' => [['name' => 'Flight']], 'teams' => [['name' => 'Sound']],
        'character_friends' => [['id' => 8, 'name' => 'Ally'], ['id' => -1, 'name' => 'Bad']],
        'character_enemies' => [['id' => 9, 'name' => 'Foe']],
        'volume_credits' => [['id' => 27, 'name' => 'Series']], 'issues_died_in' => [['id' => 99, 'name' => 'The End']],
        'movies' => [['name' => 'Returns']], 'description' => '<h2>Origin</h2><p>The story.</p>',
    ];
    Http::fake([
        '*/character/4005-7/*' => Http::response(['status_code' => 1, 'results' => $row]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 900, 'volume' => ['id' => 71, 'name' => 'Continuation'], 'issue_number' => '10'],
            ['id' => 1, 'volume' => ['id' => 42, 'name' => 'Origin'], 'issue_number' => '0', 'image' => ['super_url' => 'https://example.test/cover.jpg']],
            ['id' => 2, 'volume' => [], 'issue_number' => '3'],
            ['id' => 999, 'volume' => ['id' => 42], 'issue_number' => '8'],
        ]]),
    ]);

    $this->actingAs(User::factory()->create())->get(route('characters.details', ['ref' => 7]))
        ->assertInertia(fn (Assert $page) => $page->component('media/ComicCharacterPage')
            ->where('character.name', 'Echo')->where('character.origin', 'Human')->where('character.publisher', 'Press')
            ->where('character.aliases', ['Sound', 'Wave'])->where('character.powers', ['Flight'])
            ->where('character.sections.Origin.0.text', 'The story.')->where('character.debut.name', '#0')
            ->where('character.series.0.ref', '27')->where('character.movies', ['Returns'])->where('character.teams', ['Sound'])
            ->missing('character.deaths')->has('character.friends', 1)->where('character.friends.0.ref', '8')
            ->where('character.enemies.0.ref', '9')->where('character.pages', 2)->where('character.total', $size + 1)
            ->has('cards', 1)->where('cards.issue:1.ref', '42:1')
            ->where('cards.issue:1.title', 'Origin')->where('cards.issue:1.posterPath', 'https://example.test/cover.jpg')
            ->has('character.appearances', $size));

    app()->forgetScopedInstances();
    $this->get(route('characters.details', ['ref' => 7, 'page' => 999]))
        ->assertInertia(fn (Assert $page) => $page->where('cards.issue:900.ref', '71:900')->where('character.page', 2)->has('character.appearances', 1)
            ->where('character.appearances.0.ref', '900')->where('character.appearances.0.name', ''));
    Http::assertSentCount(2);
});

test('disabled comics have no character page', function () {
    $this->actingAs(User::factory()->create())->get(route('characters.details', ['ref' => 1]))->assertNotFound();
    Http::assertNothingSent();
});

test('a failed or unrelated response cannot supply a character or trigger another request', function (int $status) {
    enableComicsModule();
    Http::fake(['*/character/*' => Http::response(['status_code' => 1, 'results' => ['id' => 8, 'name' => 'Other']], $status)]);
    expect(fn () => app(ComicVineProvider::class)->character('7', 1))->toThrow(ProviderException::class);
    Http::assertSentCount(1);
})->with([200, 503]);

test('cover failure leaves a working issue link and spends no retry', function () {
    enableComicsModule();
    Http::fake([
        '*/character/*' => Http::response(['status_code' => 1, 'results' => ['id' => 7, 'name' => 'Echo', 'issue_credits' => [['id' => 1, 'name' => 'Story']]]]),
        '*/issues/*' => Http::response([], 503),
    ]);
    $profile = app(ComicVineProvider::class)->character('7', 1);
    expect(app(ComicVineProvider::class)->characterCards('7', 1))->toBe([])->and($profile->appearances[0]->ref)->toBe('1');
    Http::assertSentCount(2);
});

test('the profile arrives before any cover request and the deferred batch never reloads the character', function (bool $expire) {
    enableComicsModule();
    config(['cache.default' => 'database']);
    Http::fake([
        '*/character/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 8, 'name' => 'Echo', 'issue_credits' => [['id' => 1, 'name' => 'Opening']],
        ]]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 1, 'volume' => ['id' => 42, 'name' => 'Origin'], 'issue_number' => '0'],
        ]]),
    ]);
    $response = $this->actingAs(User::factory()->create())->get(route('characters.details', ['ref' => 8]));
    Http::assertSentCount(1);
    if ($expire) {
        $this->travel(2)->days();
    }
    app()->forgetScopedInstances();
    $response->assertInertia(fn (Assert $page) => $page->where('character.name', 'Echo')->missing('cards')
        ->loadDeferredProps(fn (Assert $reload) => $reload->missing('character')->has('cards', $expire ? 0 : 1)->has('userStates')));
    Http::assertSentCount($expire ? 1 : 2);
})->with([false, true]);

test('disabling the cache keeps the issue index for this visit only', function () {
    enableComicsModule();
    config(['tracker.comicvine.cache.details' => 0]);
    Http::fake([
        '*/character/*' => Http::response(['status_code' => 1, 'results' => [
            'id' => 8, 'name' => 'Echo', 'issue_credits' => [['id' => 1, 'name' => 'Opening']],
        ]]),
        '*/issues/*' => Http::response(['status_code' => 1, 'results' => [
            ['id' => 1, 'volume' => ['id' => 42, 'name' => 'Origin'], 'issue_number' => '0'],
        ]]),
    ]);
    $this->actingAs(User::factory()->create())->get(route('characters.details', ['ref' => 8]))
        ->assertInertia(fn (Assert $page) => $page->where('cards.issue:1.ref', '42:1'));
    Http::assertSentCount(2);
});
