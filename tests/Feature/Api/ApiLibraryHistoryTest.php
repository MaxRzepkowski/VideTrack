<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Library\RatingScale;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

function historyReader(): User
{
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['read']);

    return $user;
}

function watchOn(User $user, MediaItem $item, string $day): void
{
    app(MarkWatched::class)->execute($user, $item, WatchedAt::at(CarbonImmutable::parse($day)));
}

/** @return list<string> */
function historyTitles(array $query): array
{
    return test()->getJson(route('api.v1.library', ['tab' => 'history', ...$query]))
        ->assertOk()
        ->json('data.*.title');
}

test('the history of shows lists every show watched in, the latest first', function () {
    $user = historyReader();
    $older = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $older->update(['title' => 'Older']);
    $newer = makeShowTree([1 => ['2020-01-01']]);
    $newer->update(['title' => 'Newer']);

    watchOn($user, episodeOf($older, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($older, 1, 2), '2026-03-02');
    watchOn($user, episodeOf($newer, 1, 1), '2026-04-01');
    watchOn($user, MediaItem::factory()->movie()->create(), '2026-05-01');

    expect(historyTitles(['type' => 'show']))->toBe(['Newer', 'Older']);
});

test('the history of shows pages and counts shows, not episodes', function () {
    $user = historyReader();

    foreach (range(1, 3) as $index) {
        $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

        foreach ([1, 2] as $episode) {
            watchOn($user, episodeOf($show, 1, $episode), "2026-0{$index}-0{$episode}");
        }
    }

    $this->getJson(route('api.v1.library', ['tab' => 'history', 'type' => 'show', 'per_page' => 2]))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.lastPage', 2);
});

test('the history of seasons lists the seasons watched in, each with its show', function () {
    $user = historyReader();
    $show = makeShowTree([1 => ['2020-01-01'], 2 => ['2021-01-01'], 3 => ['2022-01-01']]);
    $show->update(['title' => 'Severance']);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($show, 2, 1), '2026-03-02');

    $data = $this->getJson(route('api.v1.library', ['tab' => 'history', 'type' => 'season']))
        ->assertOk()
        ->json('data');

    expect(array_column($data, 'type'))->toBe(['season', 'season'])
        ->and(array_column($data, 'ref'))->toBe([seasonOf($show, 2)->provider_ref, seasonOf($show, 1)->provider_ref])
        ->and($data[0]['extra']['showTitle'])->toBe('Severance');
});

test('a show only dropped stays out of the history of shows', function () {
    $user = historyReader();
    $show = makeShowTree([1 => ['2020-01-01']]);

    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-01')));

    expect(historyTitles(['type' => 'show']))->toBe([]);
});

test('a show dropped after an episode is in the history of shows once', function () {
    $user = historyReader();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $show->update(['title' => 'Dropped']);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-05')));

    expect(historyTitles(['type' => 'show']))->toBe(['Dropped']);
});

test('the lowest rating of a history of shows reads the rating of the show', function () {
    $user = historyReader();
    $rated = makeShowTree([1 => ['2020-01-01']]);
    $rated->update(['title' => 'Rated']);
    $unrated = makeShowTree([1 => ['2020-01-01']]);

    watchOn($user, episodeOf($rated, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($unrated, 1, 1), '2026-03-02');
    app(RateItem::class)->execute($user, $rated, RatingScale::MAX);
    // A top rating on an episode does not make its show a top-rated one.
    app(RateItem::class)->execute($user, episodeOf($unrated, 1, 1), RatingScale::MAX);

    expect(historyTitles(['type' => 'show', 'min_rating' => RatingScale::MAX]))->toBe(['Rated']);
});

test('someone else watching a show leaves it out of the history of shows', function () {
    $show = makeShowTree([1 => ['2020-01-01']]);
    watchOn(User::factory()->create(), episodeOf($show, 1, 1), '2026-03-01');

    historyReader();

    expect(historyTitles(['type' => 'show']))->toBe([]);
});

test('the history of a playable type still lists the positions themselves', function () {
    $user = historyReader();
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($show, 1, 2), '2026-03-02');

    $data = $this->getJson(route('api.v1.library', ['tab' => 'history', 'type' => 'episode']))
        ->assertOk()
        ->json('data');

    expect(array_column($data, 'ref'))->toBe([episodeOf($show, 1, 2)->provider_ref, episodeOf($show, 1, 1)->provider_ref]);
});
