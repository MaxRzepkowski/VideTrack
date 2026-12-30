<?php

use App\Support\LikePattern;

test('a typed percent sign, underscore or backslash is matched as itself', function () {
    expect(LikePattern::containing('100% Wolf'))->toBe('%100\% Wolf%')
        ->and(LikePattern::containing('snake_case'))->toBe('%snake\_case%')
        ->and(LikePattern::startingWith('C:\\Games'))->toBe('C:\\\\Games%');
});

test('the library folds Unicode case and composes combining marks without removing accents', function () {
    expect(LikePattern::fold('Straße'))->toBe(LikePattern::fold('STRASSE'))
        ->and(LikePattern::fold("コ\u{3099}"))->toBe('ゴ')
        ->and(LikePattern::fold('MIŚ'))->not->toBe('mis');
});
