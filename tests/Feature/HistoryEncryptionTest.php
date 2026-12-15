<?php

use App\Models\User;

function encryptsHistory(string $url): bool
{
    return test()->actingAs(User::factory()->create())->get($url)->assertOk()->viewData('page')['encryptHistory'] ?? false;
}

test('a page with a secret keeps it encrypted in the history of a browser that can encrypt', function (string $origin) {
    expect(encryptsHistory($origin.route('settings.api-tokens.index', absolute: false)))->toBeTrue()
        ->and(encryptsHistory($origin.route('settings.webhooks.index', absolute: false)))->toBeTrue();
})->with([
    'HTTPS' => 'https://tracker.example.com',
    'localhost' => 'http://localhost',
]);

test('over plain HTTP from another computer the page stays out of encryption, which the browser cannot do there', function (string $origin) {
    expect(encryptsHistory($origin.route('settings.api-tokens.index', absolute: false)))->toBeFalse()
        ->and(encryptsHistory($origin.route('settings.webhooks.index', absolute: false)))->toBeFalse();
})->with([
    'a home network address' => 'http://192.168.1.20:8080',
    'a name' => 'http://tracker.example.com',
]);

test('a page without a secret is not encrypted', function () {
    expect(encryptsHistory('https://tracker.example.com'.route('settings.profile.edit', absolute: false)))->toBeFalse();
});
