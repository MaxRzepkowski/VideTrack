<?php

use App\Catalog\Data\IssueEntry;
use App\Catalog\Providers\ComicVine\ComicVineIssues;

test('the reading order preserves provider offsets and orders duplicate printed numbers by id', function () {
    $index = ComicVineIssues::index(['count_of_issues' => 6, 'issues' => [
        ['id' => 1, 'issue_number' => '10'],
        ['id' => 2, 'issue_number' => '2a'],
        ['id' => 13, 'issue_number' => '2'],
        ['id' => 4, 'issue_number' => '0'],
        ['id' => 5, 'issue_number' => '2', 'name' => 'Second edition'],
        ['id' => 6, 'issue_number' => ' 2B '],
    ]]);

    expect(array_column($index, 'id'))->toBe(['4', '5', '13', '2', '6', '1'])
        ->and(array_column($index, 'offset'))->toBe([3, 4, 2, 1, 5, 0])
        ->and(array_column($index, 'number'))->toBe(['0', '2', '2', '2a', '2B', '10'])
        ->and($index[0]->title)->toBe('#0')
        ->and($index[1]->title)->toBe('Second edition')
        ->and($index[4]->title)->toBe('#2B');
});

test('the reading order rejects a partial or ambiguous index as a whole', function (array $invalid) {
    $volume = ['count_of_issues' => 2, 'issues' => [['id' => 1, 'issue_number' => '0'], ...$invalid]];

    expect(ComicVineIssues::index($volume))->toBe([]);
})->with([
    'partial' => [[]],
    'invalid row' => [[false]],
    'duplicate id' => [[['id' => '1', 'issue_number' => '1']]],
    'missing id' => [[['issue_number' => '1']]],
    'blank number' => [[['id' => 2, 'issue_number' => '  ']]],
]);

test('printed numbers ignore the hash and letter case but retain suffixes and leading zeroes', function () {
    expect(IssueEntry::matchesNumber('0', '#0'))->toBeTrue()
        ->and(IssueEntry::matchesNumber('616a', ' #616A '))->toBeTrue()
        ->and(IssueEntry::matchesNumber('616a', '616'))->toBeFalse()
        ->and(IssueEntry::matchesNumber('01', '1'))->toBeFalse();
});
