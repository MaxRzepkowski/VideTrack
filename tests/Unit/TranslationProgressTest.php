<?php

use App\Support\LangFiles;

test('a translation made from older English is outdated, and pending beside the texts the language lacks', function () {
    $root = fruitLanguages(['media.apple' => LangFiles::fingerprintOf('Apple'), 'media.pear' => LangFiles::fingerprintOf('Pears')]);

    expect(langCheck($root)->problems())->toBe([])
        ->and(translationProgress($root)->coverage())->toBe(['de' => ['translated' => 2, 'total' => 3, 'outdated' => 1]])
        ->and(translationProgress($root)->pending('de'))->toBe(['media.pear' => 'Pear', 'media.plum' => 'Plum']);
});

test('a translation nobody recorded a source for is pending too', function () {
    $root = fruitLanguages(['media.apple' => LangFiles::fingerprintOf('Apple')]);

    expect(translationProgress($root)->pending('de'))->toBe(['media.pear' => 'Pear', 'media.plum' => 'Plum']);
});

test('recording what was translated takes the English it has now, keeps the rest, and forgets texts gone', function () {
    $root = fruitLanguages([
        'media.apple' => LangFiles::fingerprintOf('Apple'),
        'media.pear' => LangFiles::fingerprintOf('Pears'),
        'media.cherry' => LangFiles::fingerprintOf('Cherry'),
    ]);

    expect(translationProgress($root)->translatedFromNow('de', ['media.pear']))->toBe([
        'media.apple' => LangFiles::fingerprintOf('Apple'),
        'media.pear' => LangFiles::fingerprintOf('Pear'),
    ]);
});

test('a key the language does not translate, or English lacks, cannot be recorded', function () {
    $root = fruitLanguages([]);

    expect(translationProgress($root)->untranslated('de', ['media.pear', 'media.plum', 'media.peer']))->toBe(['media.plum', 'media.peer']);
});

test('a broken record is an error, not an empty one', function (string $record) {
    $root = fruitLanguages([]);
    file_put_contents("{$root}/lang/de/translated-from.json", $record);

    translationProgress($root)->pending('de');
})->with([
    'not JSON' => ["<<<<<<< HEAD\n{}"],
    'not a fingerprint' => ['{"media.apple": 1}'],
])->throws(Exception::class);
