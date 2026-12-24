<?php

use App\Models\MediaList;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/** The props a page is drawn with, less what names its own address. */
function pagePropsAt(string $route, array $parameters): array
{
    $page = test()->get(route($route, $parameters))->assertOk()->viewData('page');

    return Arr::except(json_decode(json_encode($page['props'], JSON_THROW_ON_ERROR), true), ['errors', 'flash', 'ziggy']);
}

test('a parameter sent as a list reads as one left out', function (string $route, array $keys) {
    Http::fake(['*' => Http::response(['results' => [], 'genres' => []])]);
    $viewer = User::factory()->create();
    $list = MediaList::factory()->for($viewer)->create();
    $this->actingAs($viewer);

    $place = match (true) {
        $route === 'users.lists.show' => ['user' => $viewer->username, 'list' => $list->id],
        str_starts_with($route, 'users.') => ['user' => $viewer->username],
        $route === 'suggestions.show' => ['shelf' => 'released-since-added'],
        default => [],
    };
    $plain = pagePropsAt($route, $place);

    foreach ($keys as $key) {
        expect(pagePropsAt($route, [...$place, $key => ['x', 'y']]))->toEqual($plain, "{$route}?{$key}[]=x");
    }
})->with([
    'history' => ['users.history', ['q', 'genre', 'sort', 'dir', 'group', 'type', 'status', 'from', 'to', 'page']],
    'ratings' => ['users.ratings', ['q', 'genre', 'sort', 'dir', 'type', 'from', 'to']],
    'favorites' => ['users.favorites', ['q', 'genre', 'sort', 'dir', 'type', 'from', 'to']],
    'in progress' => ['users.progress', ['q', 'type', 'sort', 'dir', 'status']],
    'a list' => ['users.lists.show', ['q', 'genre', 'sort', 'dir', 'type', 'from', 'to', 'page']],
    'following' => ['follows.index', ['kind', 'type', 'page']],
    'countdowns' => ['countdowns', ['q', 'type', 'sort', 'dir', 'page']],
    'the calendar' => ['calendar', ['date']],
    'statistics' => ['statistics', ['period', 'from', 'to', 'type']],
    'a shelf' => ['suggestions.show', ['q', 'type', 'origin', 'sort', 'dir', 'decade', 'page']],
    'search' => ['search', ['q', 'scope']],
    'discover' => ['discover', ['type', 'genre', 'page']],
    'imports' => ['settings.import.index', ['source']],
    'integrations' => ['settings.integrations.index', ['source']],
]);

test('a task or a check named by a list is one that does not exist', function (string $route, string $key) {
    $this->actingAs(User::factory()->admin()->create())
        ->post(route($route), [$key => ['x']])
        ->assertNotFound();
})->with([
    'a task' => ['settings.tasks.run', 'name'],
    'a check' => ['settings.instance.checks.run', 'code'],
]);

test('a day that does not exist, or is no day at all, reads as one left out', function (string $route, string $day) {
    $viewer = User::factory()->create();
    $list = MediaList::factory()->for($viewer)->create();
    $this->actingAs($viewer);
    $place = match ($route) {
        'users.lists.show' => ['user' => $viewer->username, 'list' => $list->id],
        'users.history' => ['user' => $viewer->username],
        default => [],
    };

    expect(pagePropsAt($route, [...$place, 'from' => $day, 'to' => $day]))->toEqual(pagePropsAt($route, $place));
})->with(['users.history', 'users.lists.show', 'statistics'])->with(['2026-02-31', '2026-13-01', '2026-1-5', 'yesterday']);

test('a day that exists reaches the page', function () {
    $viewer = User::factory()->create();
    $this->actingAs($viewer);

    expect(json_encode(pagePropsAt('users.history', ['user' => $viewer->username, 'from' => '2024-02-29'])))->toContain('2024-02-29');
});
