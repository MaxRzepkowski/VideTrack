<?php

use App\Accounts\AccountEmail;

test('an address takes one form whichever way it is typed', function (string $typed, string $form) {
    expect(AccountEmail::normalize($typed))->toBe($form);
})->with([
    'capitals' => ['Alex@Example.COM', 'alex@example.com'],
    'surrounding spaces' => [' alex@example.com ', 'alex@example.com'],
    'a capital beyond ASCII' => ['ÉMILE@example.com', 'émile@example.com'],
    'already in its form' => ['alex@example.com', 'alex@example.com'],
]);
