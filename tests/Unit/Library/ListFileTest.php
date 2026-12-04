<?php

use App\Library\ListFile;
use App\Library\ListFileFormat;

test('the file is named after the list, without what a file name cannot hold', function () {
    expect(ListFile::fileName('Films: 2024/2025?', ListFileFormat::Text, 'list'))->toBe('Films 20242025.txt')
        ->and(ListFile::fileName("Tabs\tand\nlines", ListFileFormat::Csv, 'list'))->toBe('Tabsandlines.csv');
});

test('a title nothing is left of takes the fallback name', function (string $title) {
    expect(ListFile::fileName($title, ListFileFormat::Csv, 'list'))->toBe('list.csv');
})->with(['...', '', '  ', '<>?']);
