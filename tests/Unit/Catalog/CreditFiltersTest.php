<?php

use App\Catalog\CatalogueShelf;
use App\Catalog\CompanyRole;
use App\Catalog\Creators\CreditFilters;
use App\Catalog\Creators\CreditOrder;
use App\Catalog\Data\CompanyCredit;
use App\Catalog\Data\CreditedTitle;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Data\PersonCredit;
use App\Catalog\Department;

function creditedFilm(string $ref, ?string $released = null, string $type = 'movie'): MediaSummary
{
    return new MediaSummary(type: $type, ref: $ref, provider: 'tmdb', title: "Film {$ref}", releaseDate: $released);
}

/** @param list<CreditedTitle> $titles */
function creditedRefs(array $titles): array
{
    return array_map(fn (CreditedTitle $title): string => $title->media->ref, $titles);
}

test('a title the person had several parts in comes once, with every part, where the catalogue first listed it', function () {
    $titles = (new CreditFilters)->titlesOf([
        new PersonCredit(creditedFilm('1'), Department::Acting, 'Neo'),
        new PersonCredit(creditedFilm('2'), Department::Directing, 'Director'),
        new PersonCredit(creditedFilm('1'), Department::Production, 'Producer'),
    ]);

    expect(creditedRefs($titles))->toBe(['1', '2'])
        ->and(array_map(fn (PersonCredit|CompanyCredit $credit): ?string => $credit->role, $titles[0]->credits))->toBe(['Neo', 'Producer']);
});

test('a part picks the titles and keeps their other parts', function () {
    $titles = (new CreditFilters(department: Department::Production))->titlesOf([
        new PersonCredit(creditedFilm('1'), Department::Acting, 'Neo'),
        new PersonCredit(creditedFilm('2'), Department::Acting, 'Wick'),
        new PersonCredit(creditedFilm('1'), Department::Production, 'Producer'),
    ]);

    expect(creditedRefs($titles))->toBe(['1'])
        ->and($titles[0]->credits)->toHaveCount(2);
});

test("a company's role and a media type pick titles the same way", function () {
    $credits = [
        new CompanyCredit(creditedFilm('1', type: 'game'), CompanyRole::Developer, CatalogueShelf::Game),
        new CompanyCredit(creditedFilm('1', type: 'game'), CompanyRole::Publisher, CatalogueShelf::Game),
        new CompanyCredit(creditedFilm('2', type: 'game'), CompanyRole::Publisher, CatalogueShelf::Game),
        new CompanyCredit(creditedFilm('3'), CompanyRole::Studio, CatalogueShelf::Movie),
    ];

    expect(creditedRefs((new CreditFilters(role: CompanyRole::Developer))->titlesOf($credits)))->toBe(['1'])
        ->and(creditedRefs((new CreditFilters(type: 'game'))->titlesOf($credits)))->toBe(['1', '2']);
});

test('release order is oldest first, undated last, ties in the catalogue order', function () {
    $titles = (new CreditFilters(order: CreditOrder::Release))->titlesOf([
        new PersonCredit(creditedFilm('undated'), Department::Acting, null),
        new PersonCredit(creditedFilm('2014', '2014-10-22'), Department::Acting, null),
        new PersonCredit(creditedFilm('1999-b', '1999-03-30'), Department::Acting, null),
        new PersonCredit(creditedFilm('1999-a', '1999-03-30'), Department::Acting, null),
    ]);

    expect(creditedRefs($titles))->toBe(['1999-b', '1999-a', '2014', 'undated']);
});

test('the catalogue order is kept as it came', function () {
    $titles = (new CreditFilters)->titlesOf([
        new PersonCredit(creditedFilm('new', '2020-01-01'), Department::Acting, null),
        new PersonCredit(creditedFilm('old', '1990-01-01'), Department::Acting, null),
    ]);

    expect(creditedRefs($titles))->toBe(['new', 'old']);
});
