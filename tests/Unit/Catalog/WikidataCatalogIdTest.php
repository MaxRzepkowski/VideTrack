<?php

use App\Catalog\MediaKind;
use App\Catalog\Relations\CatalogWork;
use App\Catalog\Wikidata\CatalogId;

test('the query fragments name every id once, by its own variable', function () {
    expect(CatalogId::variables(CatalogId::SCREEN))->toBe('?movie ?show')
        ->and(CatalogId::patterns('o', CatalogId::SCREEN))->toBe("OPTIONAL { ?o wdt:P4947 ?movie . }\nOPTIONAL { ?o wdt:P4983 ?show . }")
        ->and(CatalogId::anyBound(CatalogId::SCREEN))->toBe('BOUND(?movie) || BOUND(?show)');
});

test('a row becomes a work per id bound to a number, in the catalog the resolver reads', function () {
    $row = [
        'movie' => ['type' => 'literal', 'value' => '603'],
        'show' => ['type' => 'literal', 'value' => 'not-a-number'],
    ];

    expect(CatalogId::works($row, CatalogId::SCREEN))->toEqual([
        'movie:603' => new CatalogWork(MediaKind::Movie, ['tmdb' => '603']),
    ]);
});

test('an id is read as our catalog writes it, and anything else filed under its property is nothing', function (CatalogId $id, string $wikidata, ?string $ours) {
    expect($id->ourValue($wikidata))->toBe($ours);
})->with([
    'a comic volume' => [CatalogId::Comic, '4050-18166', '18166'],
    'a comic character' => [CatalogId::Comic, '4005-1699', null],
    'a hyphenated ISBN-13' => [CatalogId::Isbn, '978-0-261-10221-7', '9780261102217'],
    'an ISBN-10, in its 13-digit spelling' => [CatalogId::Isbn, '0-261-10221-4', '9780261102217'],
    'not an ISBN' => [CatalogId::Isbn, '12-34', null],
    'a game number' => [CatalogId::Game, '2262', '2262'],
    'a manga slug' => [CatalogId::Manga, 'berserk', null],
]);

test('a title of ours is found by the id of its kind and catalog, an ISBN never', function () {
    expect(CatalogId::finding(MediaKind::Manga, 'mal'))->toBe(CatalogId::Manga)
        ->and(CatalogId::finding(MediaKind::Book, 'goodreads'))->toBe(CatalogId::Goodreads)
        ->and(CatalogId::finding(MediaKind::Book, 'isbn'))->toBeNull()
        ->and(CatalogId::finding(MediaKind::Book, 'hardcover'))->toBeNull()
        ->and(CatalogId::Comic->wikidataValue('18166'))->toBe('4050-18166')
        ->and(CatalogId::Game->wikidataValue('2262'))->toBe('2262');
});

test('of a comic\'s Comic Vine numbers only its volume\'s is bound', function () {
    expect(CatalogId::patterns('o', [CatalogId::Comic], '_any'))
        ->toBe('OPTIONAL { ?o wdt:P5905 ?comic_any . FILTER(STRSTARTS(?comic_any, "4050-")) }');
});
