<?php

use App\Support\LangCheck;
use App\Support\LangFiles;
use App\Support\TranslationProgress;

/** The commands read this lang directory instead of the app's own. */
function useLangFixture(string $root): void
{
    app()->instance(LangFiles::class, new LangFiles("{$root}/lang"));
    app()->instance(LangCheck::class, langCheck($root));
    app()->instance(TranslationProgress::class, translationProgress($root));
}

function germanWithAnOldPear(): string
{
    return fruitLanguages(['media.apple' => LangFiles::fingerprintOf('Apple'), 'media.pear' => LangFiles::fingerprintOf('Pears')]);
}

test('the check counts the texts translated from older English, without failing', function () {
    useLangFixture(germanWithAnOldPear());

    $this->artisan('lang:check')
        ->expectsOutput('de: 2 of 3 texts translated, 1 from an older source (lang:pending de)')
        ->assertSuccessful();
});

test('pending lists what a language has to translate, with its English', function () {
    useLangFixture(germanWithAnOldPear());

    $this->artisan('lang:pending', ['locale' => 'de'])
        ->expectsOutput(json_encode(['media.pear' => 'Pear', 'media.plum' => 'Plum'], JSON_PRETTY_PRINT))
        ->assertSuccessful();
});

test('stamping the keys translated leaves only what is still missing', function () {
    $root = germanWithAnOldPear();
    useLangFixture($root);

    $this->artisan('lang:stamp', ['locale' => 'de', 'keys' => ['media.pear']])->assertSuccessful();

    expect(app(TranslationProgress::class)->pending('de'))->toBe(['media.plum' => 'Plum'])
        ->and(json_decode((string) file_get_contents("{$root}/lang/de/translated-from.json"), true))->toBe([
            'media.apple' => LangFiles::fingerprintOf('Apple'),
            'media.pear' => LangFiles::fingerprintOf('Pear'),
        ]);
});

test('stamping everything records every text the language translates', function () {
    useLangFixture(germanWithAnOldPear());

    $this->artisan('lang:stamp', ['locale' => 'de', '--all' => true])->assertSuccessful();

    expect(app(TranslationProgress::class)->coverage())->toBe(['de' => ['translated' => 2, 'total' => 3, 'outdated' => 0]]);
});

test('a complete language is refused', function () {
    useLangFixture(germanWithAnOldPear());

    $this->artisan('lang:pending', ['locale' => 'pl'])->assertFailed();
    $this->artisan('lang:stamp', ['locale' => 'pl', '--all' => true])->assertFailed();
});

test('stamping names the keys or passes --all, never both or neither', function (array $arguments) {
    useLangFixture(germanWithAnOldPear());

    $this->artisan('lang:stamp', ['locale' => 'de', ...$arguments])->assertFailed();
})->with([
    'neither' => [[]],
    'both' => [['keys' => ['media.pear'], '--all' => true]],
]);

test('a key mistyped or not translated yet stamps nothing and says so', function () {
    $root = germanWithAnOldPear();
    useLangFixture($root);
    $before = file_get_contents("{$root}/lang/de/translated-from.json");

    $this->artisan('lang:stamp', ['locale' => 'de', 'keys' => ['media.pear', 'media.peer', 'media.plum']])
        ->expectsOutputToContain('media.peer, media.plum')
        ->assertFailed();

    expect(file_get_contents("{$root}/lang/de/translated-from.json"))->toBe($before);
});
