<?php

use App\Catalog\MediaTypeDefinition;
use App\Enums\PositionStatus;
use App\Library\Data\EpisodePointer;
use App\Library\Data\HistoryState;
use App\Library\Data\ReadingProgress;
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
    'a film watched' => [$movie, new HistoryState(watched: true, plays: 1, played: true), true],
    'a film dropped' => [$movie, new HistoryState(droppedAt: $at, played: true, status: PositionStatus::Dropped, latestDropped: true), true],
    'a film started over from a drop, the drop under it' => [$movie, new HistoryState(droppedAt: $at, played: true, status: PositionStatus::OnHold), true],
    'a film started over from a drop nobody dated' => [$movie, new HistoryState(played: true, status: PositionStatus::OnHold), true],
    'an episode watched' => [$episode, new HistoryState(watched: true, plays: 1, played: true), false],
    'a show half way' => [$show, new HistoryState(watchedEpisodes: 3), false],
    'a show watched to its end' => [$show, new HistoryState(watched: true, watchedEpisodes: 10), true],
    'a show dropped after an episode' => [$show, new HistoryState(status: PositionStatus::Dropped, watchedEpisodes: 3), true],
    'a show dropped untouched' => [$show, new HistoryState(status: PositionStatus::Dropped, watchedEpisodes: 0), false],
    'a season dropped with its show' => [$season, new HistoryState(status: PositionStatus::Dropped, statusInherited: true, watchedEpisodes: 3), false],
]);

test('a preview carries the gap and cycle identity without changing the saved history', function () {
    $stored = new HistoryState(cycle: 2, cycleId: 7, completedCycles: 1, status: PositionStatus::InProgress, inProgress: true);
    $next = new EpisodePointer('issue', '42:103', 'Signal', 4, null, '3');
    $visible = $stored->withReading(new ReadingProgress(1, 3, $next, skipped: 1, position: 3, nextId: 81));
    expect($visible->nextEpisode)->toBe($next)->and($visible->nextEpisodeId)->toBe(81)
        ->and($visible->position)->toBe(3)->and($visible->remainingEpisodes)->toBe(1)
        ->and($visible->cycleId)->toBe(7)->and($visible->completedCycles)->toBe(1);
    $complete = $visible->withReading(new ReadingProgress(1, 2, skipped: 1));
    expect($complete->nextEpisodeId)->toBeNull()->and($complete->nextEpisode)->toBeNull()
        ->and($complete->completedCycles)->toBe(2)->and($complete->status)->toBeNull()
        ->and($complete->withReading(new ReadingProgress(1, 2, skipped: 1))->completedCycles)->toBe(2)
        ->and($stored->status)->toBe(PositionStatus::InProgress)->and($stored->nextEpisodeId)->toBeNull();
});

test('a series skipped from start to finish does not count as a read', function () {
    $state = (new HistoryState)->withReading(new ReadingProgress(0, 3, skipped: 3));
    expect($state->watched)->toBeFalse()->and($state->completedCycles)->toBe(0)->and($state->progress)->toBeNull();
});
