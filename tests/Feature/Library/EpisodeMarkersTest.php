<?php

use App\Catalog\EpisodeBadge;
use App\Catalog\EpisodeType;
use App\Catalog\TitleStatus;
use App\Library\ClosesRun;
use App\Library\EpisodeMarkers;
use Illuminate\Database\Eloquent\Collection;

/**
 * What one episode of a show is marked with.
 *
 * @param  array<int, int>  $seasons  season number => how many episodes it has
 * @param  array{0: int, 1: int}  $episode  season and episode number
 * @return array{badge: EpisodeBadge|null, closes: ClosesRun|null}
 */
function markersOf(array $seasons, array $episode, ?EpisodeType $type = null, ?TitleStatus $status = null): array
{
    $show = makeShowTree(array_map(fn (int $episodes): array => array_fill(0, $episodes, '2020-01-01'), $seasons));
    $show->update(['status' => $status]);
    $marked = episodeOf($show, ...$episode);
    $marked->update(['metadata' => $type === null ? null : ['episodeType' => $type->value]]);
    $marked->load('parent');

    return app(EpisodeMarkers::class)->of(new Collection([$marked]), new Collection([$show->id => $show]))[$marked->id];
}

test('an episode is marked by its place in the show and by what the provider calls it', function (array $seasons, array $episode, ?EpisodeType $type, ?TitleStatus $status, ?EpisodeBadge $badge, ?ClosesRun $closes) {
    expect(markersOf($seasons, $episode, $type, $status))->toBe(['badge' => $badge, 'closes' => $closes]);
})->with([
    'the first of the first season' => [[1 => 3, 2 => 3], [1, 1], null, null, EpisodeBadge::SeriesPremiere, null],
    'the first of a show numbered from its second season' => [[2 => 3, 3 => 3], [2, 1], null, null, EpisodeBadge::SeriesPremiere, null],
    'the first of the first season, specials beside it' => [[0 => 2, 1 => 3], [1, 1], null, null, EpisodeBadge::SeriesPremiere, null],
    'the first special' => [[0 => 2, 1 => 3], [0, 1], null, null, null, null],
    'the last special known' => [[0 => 2, 1 => 3], [0, 2], null, null, EpisodeBadge::SeasonFinale, null],
    'the first of a later season' => [[1 => 3, 2 => 3], [2, 1], null, null, EpisodeBadge::SeasonPremiere, null],
    'the only one of the last season' => [[1 => 3, 2 => 1], [2, 1], null, TitleStatus::Ended, EpisodeBadge::SeasonPremiere, ClosesRun::Series],
    'one in the middle' => [[1 => 3], [1, 2], null, TitleStatus::Ended, null, null],
    'a named break' => [[1 => 3], [1, 2], EpisodeType::MidSeason, TitleStatus::Ended, EpisodeBadge::MidSeasonFinale, null],
    'a break that is the last one known' => [[1 => 3], [1, 3], EpisodeType::MidSeason, TitleStatus::ReturningSeries, EpisodeBadge::MidSeasonFinale, null],
    'a named finale of an earlier season' => [[1 => 3, 2 => 3], [1, 3], EpisodeType::Finale, TitleStatus::Ended, EpisodeBadge::SeasonFinale, null],
    'a named finale of an ended show' => [[1 => 3, 2 => 3], [2, 3], EpisodeType::Finale, TitleStatus::Ended, EpisodeBadge::SeriesFinale, ClosesRun::Series],
    'a named finale of a returning show' => [[1 => 3, 2 => 3], [2, 3], EpisodeType::Finale, TitleStatus::ReturningSeries, EpisodeBadge::SeasonFinale, ClosesRun::Season],
    'the last known of an earlier season' => [[1 => 3, 2 => 3], [1, 3], null, TitleStatus::Ended, EpisodeBadge::SeasonFinale, null],
    'the last known of an ended show' => [[1 => 3], [1, 3], null, TitleStatus::Ended, EpisodeBadge::SeriesFinale, ClosesRun::Series],
    'the last known of a returning show' => [[1 => 3], [1, 3], null, TitleStatus::ReturningSeries, EpisodeBadge::SeasonFinale, ClosesRun::Season],
    'the last known, called ordinary' => [[1 => 3], [1, 3], EpisodeType::Standard, TitleStatus::Ended, null, null],
]);
