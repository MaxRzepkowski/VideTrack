<?php

use App\Actions\Media\ResolveIssueMatches;
use App\Catalog\Data\IssueEntry;

test('printed issue numbers preserve zeroes, suffixes and punctuation', function (string $printed, string $input, bool $matches) {
    expect(IssueEntry::matchesNumber($printed, $input))->toBe($matches);
})->with([
    ['0', ' #0 ', true],
    ['500A', '#500a', true],
    ['1.5', '1.5', true],
    ['1/2', '1/2', true],
    ['500', '500A', false],
    ['001', '1', false],
    ['0', '', false],
]);

test('issue lookup keeps every matching edition in index order', function () {
    $entries = [
        new IssueEntry('11', '500', 'Main', 0),
        new IssueEntry('13', '500A', 'Variant', 1),
        new IssueEntry('12', '500', 'Reprint', 2),
    ];
    $lookup = new ResolveIssueMatches;

    expect($lookup->execute('42', $entries, '#500', 'part'))->toBe([
        ['type' => 'part', 'ref' => '42:11', 'issueNumber' => '500', 'title' => 'Main'],
        ['type' => 'part', 'ref' => '42:12', 'issueNumber' => '500', 'title' => 'Reprint'],
    ])->and($lookup->execute('42', $entries, '501', 'part'))->toBe([]);
});
