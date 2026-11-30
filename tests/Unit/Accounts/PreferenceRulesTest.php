<?php

use App\Accounts\Preferences\PreferenceRules;

test('validated settings are stored in the kind their default has', function (array $validated, array $stored) {
    expect(PreferenceRules::stored($validated))->toBe($stored);
})->with([
    'a flag sent as text' => [['calendar_dropped' => '0', 'spoiler_protection' => '1'], ['calendar_dropped' => false, 'spoiler_protection' => true]],
    'a number sent as text' => [['reading_pace_pages' => '80'], ['reading_pace_pages' => 80]],
    'a country in capitals' => [['region' => 'pl'], ['region' => 'PL']],
    'no country' => [['region' => null], ['region' => null]],
    'a choice as it is' => [['up_next_sort' => 'title'], ['up_next_sort' => 'title']],
    'a setting of parts as it is' => [['type_sources' => ['movie' => ['calendar' => ['backlog']]]], ['type_sources' => ['movie' => ['calendar' => ['backlog']]]]],
]);
