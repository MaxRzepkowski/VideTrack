<?php

use App\Integrations\Import\ImportCatalog;
use App\Integrations\Import\ImportIssueHistory;
use App\Integrations\Import\ImportRun;
use App\Library\BackfillBatch;
use App\Models\User;

/** The report of a run that matched two titles by name, in one language. */
function importReport(string $locale, int $rows = 12): string
{
    $user = User::factory()->create();
    $run = new ImportRun($user, $locale, BackfillBatch::begin($user), app(ImportCatalog::class), app(ImportIssueHistory::class));
    $run->matchedByTitle('one');
    $run->matchedByTitle('two');

    return $run->report($rows, $rows)->summary;
}

test('the counts of a report are grouped as the language groups them', function () {
    expect(importReport('en', 12030))->toContain('12,030')
        ->and(importReport('de', 12030))->toContain('12.030');
});

test('the sentences of a report are joined as the language joins them', function () {
    expect(importReport('en'))->toMatch('/^[^.]+\. [^.]+\. [^.]+\.$/')
        ->and(importReport('ja'))->toMatch('/。\S/u')->not->toContain('。 ');
});
