<?php

use App\Catalog\EpisodeBadge;
use App\Catalog\EpisodeType;

test('the episode opening a season premieres it, the first season the series', function () {
    expect(EpisodeBadge::of(EpisodeType::Standard, specials: false, opensSeason: true, inFirstSeason: true, inLastSeasonOfEndedShow: false))->toBe(EpisodeBadge::SeriesPremiere)
        ->and(EpisodeBadge::of(null, specials: false, opensSeason: true, inFirstSeason: false, inLastSeasonOfEndedShow: false))->toBe(EpisodeBadge::SeasonPremiere)
        // A premiere stays one even where the provider calls the same episode a finale.
        ->and(EpisodeBadge::of(EpisodeType::Finale, specials: false, opensSeason: true, inFirstSeason: false, inLastSeasonOfEndedShow: true))->toBe(EpisodeBadge::SeasonPremiere)
        ->and(EpisodeBadge::of(EpisodeType::Standard, specials: true, opensSeason: true, inFirstSeason: false, inLastSeasonOfEndedShow: false))->toBeNull();
});

test('a break or a finale is named by the type, the series finale when the show ended with it', function (?EpisodeType $type, bool $ended, bool $lastKnown, ?EpisodeBadge $badge) {
    expect(EpisodeBadge::of($type, specials: false, opensSeason: false, inFirstSeason: false, inLastSeasonOfEndedShow: $ended, lastKnown: $lastKnown))->toBe($badge);
})->with([
    'a break' => [EpisodeType::MidSeason, false, false, EpisodeBadge::MidSeasonFinale],
    'a break, last known' => [EpisodeType::MidSeason, true, true, EpisodeBadge::MidSeasonFinale],
    'a finale' => [EpisodeType::Finale, false, false, EpisodeBadge::SeasonFinale],
    'a finale of an ended show' => [EpisodeType::Finale, true, false, EpisodeBadge::SeriesFinale],
    'an ordinary one, last known' => [EpisodeType::Standard, true, true, null],
    'an untyped one' => [null, true, false, null],
    'an untyped one, last known' => [null, false, true, EpisodeBadge::SeasonFinale],
    'an untyped one, last known of an ended show' => [null, true, true, EpisodeBadge::SeriesFinale],
]);

test('a premiere of the series or of a season opens its season, a finale does not', function () {
    $premieres = array_column(array_map(fn (EpisodeBadge $badge): array => [$badge->value, $badge->isPremiere()], EpisodeBadge::cases()), 1, 0);

    expect($premieres)->toBe([
        'series_premiere' => true,
        'season_premiere' => true,
        'mid_season_finale' => false,
        'series_finale' => false,
        'season_finale' => false,
    ]);
});

test('a break, a season end and a series end are finales, a premiere is not', function () {
    $finales = array_column(array_map(fn (EpisodeBadge $badge): array => [$badge->value, $badge->isFinale()], EpisodeBadge::cases()), 1, 0);

    expect($finales)->toBe([
        'series_premiere' => false,
        'season_premiere' => false,
        'mid_season_finale' => true,
        'series_finale' => true,
        'season_finale' => true,
    ]);
});
