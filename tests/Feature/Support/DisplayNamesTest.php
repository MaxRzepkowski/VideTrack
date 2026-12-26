<?php

use App\Support\DisplayNames;

test('a code is named in the asked language, an unknown one not at all', function () {
    expect(DisplayNames::country('DE', 'pl'))->toBe('Niemcy')
        ->and(DisplayNames::country('XQ', 'pl'))->toBeNull()
        ->and(DisplayNames::language('de', 'pl'))->toBe('niemiecki')
        ->and(DisplayNames::language('yue', 'pl'))->toBe('kantoński')
        ->and(DisplayNames::language('xx', 'pl'))->toBeNull();
});

test('a code out of use keeps a name of its own, not that of what took it over', function () {
    expect(DisplayNames::country('SU', 'pl'))->toBe('Związek Radziecki')
        ->and(DisplayNames::country('SU', 'en'))->toBe('Soviet Union')
        ->and(DisplayNames::language('mo', 'pl'))->toBe('mołdawski');
});

test('the pages name the same former codes by the same texts', function () {
    $front = (string) file_get_contents(resource_path('js/lib/displayNames.ts'));
    preg_match_all("/^    (\w+): \(\) => trans\('([^']+)'\),$/m", $front, $entries);

    expect(array_combine($entries[1], $entries[2]))
        ->toEqual([...DisplayNames::FORMER_COUNTRIES, ...DisplayNames::FORMER_LANGUAGES]);
});
