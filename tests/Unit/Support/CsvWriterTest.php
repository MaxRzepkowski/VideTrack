<?php

use App\Support\CsvWriter;

/** @param  list<string|int|null>  $cells */
function csvLine(array $cells): string
{
    $out = fopen('php://memory', 'w+') ?: throw new RuntimeException('No memory stream.');
    CsvWriter::row($out, $cells);
    rewind($out);

    return (string) stream_get_contents($out);
}

test('a field a comma, a quote or a line break would split is quoted, the quote doubled', function () {
    expect(csvLine(['Crouching Tiger, "Hidden" Dragon', 2000, null]))->toBe("\"Crouching Tiger, \"\"Hidden\"\" Dragon\",2000,\n");
});

test('a backslash before a quote is a character, not an escape', function () {
    expect(csvLine(['ends with \\"', 'next']))->toBe("\"ends with \\\"\"\",next\n");
});

test('a cell a spreadsheet would run as a formula opens with an apostrophe', function (string $cell) {
    expect(csvLine([$cell]))->toBe("'{$cell}\n");
})->with(['=1+1', '+1', '-1', '@SUM(A1)']);

test('numbers and blanks are left as they are', function () {
    expect(csvLine([-3, '', null]))->toBe("-3,,\n");
});
