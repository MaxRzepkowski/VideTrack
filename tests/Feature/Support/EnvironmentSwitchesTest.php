<?php

use Illuminate\Support\Env;

/** The tracker's settings as an instance with this one variable set reads them. */
function trackerConfigWith(string $variable, string $value): array
{
    $environment = Env::getRepository();
    $before = $environment->get($variable);
    $environment->set($variable, $value);

    try {
        return require config_path('tracker.php');
    } finally {
        $before === null ? $environment->clear($variable) : $environment->set($variable, $before);
    }
}

test('the update check is off for every way of writing no', function (string $written, bool $asks) {
    expect(trackerConfigWith('CHECK_FOR_UPDATES', $written)['check_for_updates'])->toBe($asks);
})->with([
    ['true', true],
    ['on', true],
    ['1', true],
    ['false', false],
    ['off', false],
    ['no', false],
    ['0', false],
]);

test('a completion threshold is read as a percent', function (string $written, int $percent) {
    expect(trackerConfigWith('SCROBBLE_COMPLETION_THRESHOLD', $written)['scrobble']['completion_threshold'])->toBe($percent);
})->with([
    'the lowest' => ['1', 1],
    'one between' => ['90', 90],
    'the highest' => ['100', 100],
    'with its sign' => ['90%', 90],
]);

test('a completion threshold that is no percent leaves the default', function (string $written) {
    expect(trackerConfigWith('SCROBBLE_COMPLETION_THRESHOLD', $written)['scrobble']['completion_threshold'])
        ->toBe(config('tracker.scrobble.completion_threshold'));
})->with([
    'a share' => ['0.85'],
    'a blank' => [''],
    'zero' => ['0'],
    'over the whole' => ['101'],
    'a word' => ['most'],
]);
