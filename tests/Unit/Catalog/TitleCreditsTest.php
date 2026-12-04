<?php

use App\Catalog\Data\CreditData;
use App\Catalog\Data\TitleCredits;
use App\Catalog\Department;

function billed(string $ref, Department $department = Department::Acting, int $order = 0): CreditData
{
    return new CreditData(personRef: $ref, provider: 'tmdb', name: "Person {$ref}", profilePath: null, department: $department, role: null, order: $order);
}

test('the head of the cast is the top of the billing, however the catalogue listed it', function () {
    $head = TitleCredits::head([billed('c', order: 2), billed('a', order: 0), billed('b', order: 1)], [], castShown: 2);

    expect(array_map(fn (CreditData $credit): string => $credit->personRef, $head->cast))->toBe(['a', 'b']);
});

test('the crew in the head is who made the title, cut where the caller has room', function () {
    $crew = [
        billed('director', Department::Directing),
        billed('caterer', Department::Crew),
        billed('writer', Department::Writing),
        billed('producer', Department::Production),
        billed('second writer', Department::Writing),
    ];

    expect(array_map(fn (CreditData $credit): string => $credit->personRef, TitleCredits::head([], $crew, 1)->crew))->toBe(['director', 'writer', 'second writer'])
        ->and(TitleCredits::head([], $crew, 1, crewShown: 2)->crew)->toHaveCount(2);
});
