<?php

use App\Actions\Library\DropAttempt;
use App\Actions\Library\MarkWatched;
use App\Actions\Library\RateItem;
use App\Enums\PlayOutcome;
use App\Http\Requests\Api\V1\PageRequest;
use App\Library\HistoryGrouping;
use App\Library\RatingScale;
use App\Library\WatchedAt;
use App\Models\MediaItem;
use App\Models\User;
use Carbon\CarbonImmutable;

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
    $user = apiUser(['read']);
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
    $user = apiUser(['read']);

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
    $user = apiUser(['read']);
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
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01']]);

    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-01')));

    expect(historyTitles(['type' => 'show']))->toBe([]);
});

test('a show dropped after an episode is in the history of shows once', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);
    $show->update(['title' => 'Dropped']);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-05')));

    expect(historyTitles(['type' => 'show']))->toBe(['Dropped']);
});

test('the lowest rating of a history of shows reads the rating of the show', function () {
    $user = apiUser(['read']);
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

    apiUser(['read']);

    expect(historyTitles(['type' => 'show']))->toBe([]);
});

test('the history of a playable type still lists the positions themselves', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($show, 1, 2), '2026-03-02');

    $data = $this->getJson(route('api.v1.library', ['tab' => 'history', 'type' => 'episode']))
        ->assertOk()
        ->json('data');

    expect(array_column($data, 'ref'))->toBe([episodeOf($show, 1, 2)->provider_ref, episodeOf($show, 1, 1)->provider_ref]);
});

/** @return array<string, mixed> */
function historyUnder(MediaItem $item, array $query = []): array
{
    return test()->getJson(route('api.v1.media.history.index', ['type' => $item->type, 'ref' => $item->provider_ref, ...$query]))
        ->assertOk()
        ->json();
}

test('the history of a show lists its episodes, the latest first, each named', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01'], 2 => ['2021-01-01']]);
    seasonOf($show, 2)->children()->firstOrFail()->update(['title' => 'Pilot of the second']);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($show, 2, 1), '2026-03-02');

    $data = historyUnder($show)['data'];

    expect(array_column(array_column($data, 'media'), 'ref'))->toBe([episodeOf($show, 2, 1)->provider_ref, episodeOf($show, 1, 1)->provider_ref])
        ->and($data[0]['media']['title'])->toBe('Pilot of the second')
        ->and($data[0]['media']['extra']['seasonNumber'])->toBe(2)
        ->and($data[0]['media']['state']['watched'])->toBeTrue()
        ->and($data[0]['outcome'])->toBe(PlayOutcome::Completed->value)
        ->and($data[0]['id'])->toBeInt();
});

test('the history of a show carries a drop of the show itself', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-05')));

    $data = historyUnder($show)['data'];

    expect(array_column($data, 'outcome'))->toBe([PlayOutcome::Dropped->value, PlayOutcome::Completed->value])
        ->and($data[0]['media']['type'])->toBe('show');
});

test('the history of a season keeps to its own episodes', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01'], 2 => ['2021-01-01']]);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, episodeOf($show, 2, 1), '2026-03-02');

    expect(array_column(array_column(historyUnder(seasonOf($show, 1))['data'], 'media'), 'ref'))
        ->toBe([episodeOf($show, 1, 1)->provider_ref]);
});

test('the history of a show pages its entries', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08', '2020-01-15']]);

    foreach ([1, 2, 3] as $episode) {
        watchOn($user, episodeOf($show, 1, $episode), "2026-03-0{$episode}");
    }

    $answer = historyUnder($show, ['per_page' => 2, 'page' => 2]);

    expect($answer['data'])->toHaveCount(1)
        ->and($answer['meta']['total'])->toBe(3)
        ->and($answer['meta']['currentPage'])->toBe(2)
        ->and($answer['data'][0]['media']['ref'])->toBe(episodeOf($show, 1, 1)->provider_ref);
});

test('the history of a show leaves out what someone else watched', function () {
    $show = makeShowTree([1 => ['2020-01-01']]);
    watchOn(User::factory()->create(), episodeOf($show, 1, 1), '2026-03-01');

    apiUser(['read']);

    expect(historyUnder($show)['data'])->toBe([]);
});

test('the history of a position nobody stored is empty, not missing', function () {
    apiUser(['read']);

    $answer = $this->getJson(route('api.v1.media.history.index', ['type' => 'movie', 'ref' => '999999']))
        ->assertOk()
        ->json();

    expect($answer['data'])->toBe([])
        ->and($answer['meta']['total'])->toBe(0)
        ->and($answer['links']['first'])->toBe(route('api.v1.media.history.index', ['type' => 'movie', 'ref' => '999999', 'page' => 1]));
});

test('the history of a film holds the same entries as its plays', function () {
    $user = apiUser(['read']);
    $movie = MediaItem::factory()->movie()->create();

    watchOn($user, $movie, '2026-01-01');
    watchOn($user, $movie, '2026-02-01');

    $plays = $this->getJson(route('api.v1.media.plays.index', ['type' => 'movie', 'ref' => $movie->provider_ref]))->json('data');
    $history = historyUnder($movie)['data'];

    expect(array_map(fn (array $entry): array => array_diff_key($entry, ['media' => true]), $history))->toBe($plays);
});

test('the plays of a show stay the entries on the show alone', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08']]);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-05')));

    $plays = $this->getJson(route('api.v1.media.plays.index', ['type' => 'show', 'ref' => $show->provider_ref]))->json('data');

    expect(array_column($plays, 'outcome'))->toBe([PlayOutcome::Dropped->value]);
});

test('a page of the history of a show above the cap is refused', function () {
    apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01']]);

    $this->getJson(route('api.v1.media.history.index', ['type' => 'show', 'ref' => $show->provider_ref, 'per_page' => PageRequest::MAX_PER_PAGE + 1]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');
});

test('the history by title gives one row per title, the latest first', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08'], 2 => ['2021-01-01']]);
    $show->update(['title' => 'Show']);
    $movie = MediaItem::factory()->movie()->create(['title' => 'Film']);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, $movie, '2026-03-02');
    watchOn($user, episodeOf($show, 1, 2), '2026-03-03');
    watchOn($user, episodeOf($show, 2, 1), '2026-03-04');

    $this->getJson(route('api.v1.library', ['tab' => 'history', 'by' => HistoryGrouping::Title->value]))
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.title', 'Show')
        ->assertJsonPath('data.1.title', 'Film');
});

test('the history by title keeps to one type when asked', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01']]);
    $show->update(['title' => 'Show']);

    watchOn($user, episodeOf($show, 1, 1), '2026-03-01');
    watchOn($user, MediaItem::factory()->movie()->create(), '2026-03-02');

    expect(historyTitles(['type' => 'show', 'by' => HistoryGrouping::Title->value]))->toBe(['Show']);
});

test('the history by title leaves out a title only dropped', function () {
    $user = apiUser(['read']);
    $show = makeShowTree([1 => ['2020-01-01']]);

    app(DropAttempt::class)->execute($user, $show, WatchedAt::at(CarbonImmutable::parse('2026-03-01')));

    expect(historyTitles(['by' => HistoryGrouping::Title->value]))->toBe([]);
});

test('grouping by title is refused outside the history and for a type below a title', function () {
    apiUser(['read']);

    $this->getJson(route('api.v1.library', ['tab' => 'ratings', 'by' => HistoryGrouping::Title->value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('by');

    $this->getJson(route('api.v1.library', ['tab' => 'history', 'type' => 'season', 'by' => HistoryGrouping::Title->value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('type');

    $this->getJson(route('api.v1.library', ['by' => 'everything']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('by');

    $this->getJson(route('api.v1.library', ['by' => ['title']]))
        ->assertUnprocessable()->assertJsonValidationErrors('by');

    $this->getJson(route('api.v1.library', ['tab' => ['history'], 'by' => 'title']))
        ->assertUnprocessable()->assertJsonValidationErrors('tab');
});
