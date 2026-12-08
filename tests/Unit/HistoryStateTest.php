<?php

use App\Catalog\MediaTypeDefinition;
use App\Enums\PositionStatus;
use App\Library\Data\HistoryState;
use Carbon\CarbonImmutable;

$show = new MediaTypeDefinition(code: 'show', provider: 'tmdb', userStatus: true, childType: 'season');
$season = new MediaTypeDefinition(code: 'season', provider: 'tmdb', parentType: 'show', childType: 'episode');
$movie = new MediaTypeDefinition(code: 'movie', provider: 'tmdb', playable: true, userStatus: true);
$episode = new MediaTypeDefinition(code: 'episode', provider: 'tmdb', playable: true, parentType: 'season');
$at = CarbonImmutable::parse('2026-03-01 20:00');

test('whether a new attempt can open beside the history', function (MediaTypeDefinition $definition, HistoryState $state, bool $startsOver) {
    expect($state->startsOver($definition))->toBe($startsOver);
})->with([
    'a film never watched' => [$movie, new HistoryState, false],
    'a film watched' => [$movie, new HistoryState(watched: true, plays: 1), true],
    'a film dropped' => [$movie, new HistoryState(droppedAt: $at, status: PositionStatus::Dropped, latestDropped: true), true],
    'a film started over from a drop, the drop under it' => [$movie, new HistoryState(droppedAt: $at, status: PositionStatus::OnHold), true],
    'an episode watched' => [$episode, new HistoryState(watched: true, plays: 1), false],
    'a show half way' => [$show, new HistoryState(watchedEpisodes: 3), false],
    'a show watched to its end' => [$show, new HistoryState(watched: true, watchedEpisodes: 10), true],
    'a show dropped after an episode' => [$show, new HistoryState(status: PositionStatus::Dropped, watchedEpisodes: 3), true],
    'a show dropped untouched' => [$show, new HistoryState(status: PositionStatus::Dropped, watchedEpisodes: 0), false],
    'a season dropped with its show' => [$season, new HistoryState(status: PositionStatus::Dropped, statusInherited: true, watchedEpisodes: 3), false],
]);
