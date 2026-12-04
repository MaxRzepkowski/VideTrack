<?php

use App\Catalog\ItemMetadata;
use App\Catalog\MediaTypeDefinition;
use App\Catalog\MediaTypeRegistry;
use App\Catalog\TitleIds;

function titleIds(): TitleIds
{
    $registry = new MediaTypeRegistry;
    $registry->register(new MediaTypeDefinition(code: 'show', provider: 'tmdb'));
    $registry->register(new MediaTypeDefinition(code: 'episode', provider: 'tmdb', parentType: 'season'));
    $registry->register(new MediaTypeDefinition(code: 'book', provider: 'hardcover'));

    return new TitleIds($registry);
}

test('a title is named by its own catalogue first, then by the others its provider gave', function () {
    $show = ItemMetadata::fromStored(['imdbId' => 'tt0944947', 'tvdbId' => 121361, 'wikidataId' => 'Q23572']);
    $book = ItemMetadata::fromStored(['isbn' => '9780618260300', 'goodreadsId' => '3686567']);

    expect(titleIds()->of('show', '1399', $show))->toBe(['tmdb' => '1399', 'imdb' => 'tt0944947', 'tvdb' => '121361', 'wikidata' => 'Q23572'])
        ->and(titleIds()->of('book', '2459845', $book))->toBe(['hardcover' => '2459845', 'goodreads' => '3686567', 'isbn' => '9780618260300']);
});

test('a part below a root has no id of its own catalogue, only the others', function () {
    expect(titleIds()->of('episode', '1399:1:1', ItemMetadata::fromStored(['imdbId' => 'tt1480055'])))->toBe(['imdb' => 'tt1480055'])
        ->and(titleIds()->of('episode', '1399:1:2', ItemMetadata::fromStored(null)))->toBe([]);
});

test('an id found to name the title joins its ids where the catalogue keeps none of that source, an ISBN in its one spelling', function () {
    $book = ItemMetadata::fromStored(['goodreadsId' => '3686567']);

    expect(titleIds()->of('book', '2459845', $book, ['goodreads' => '5907']))->toBe(['hardcover' => '2459845', 'goodreads' => '3686567'])
        ->and(titleIds()->of('book', '2459845', $book, ['isbn' => '0-306-40615-2']))->toBe(['hardcover' => '2459845', 'goodreads' => '3686567', 'isbn' => '9780306406157'])
        ->and(titleIds()->of('book', '2459845', $book, ['isbn' => 'not-an-isbn']))->toBe(['hardcover' => '2459845', 'goodreads' => '3686567']);
});
