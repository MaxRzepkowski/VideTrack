<?php

use App\Models\User;

function encryptsHistory(string $url): bool
{
    return test()->actingAs(User::factory()->create())->get($url)->assertOk()->viewData('page')['encryptHistory'] ?? false;
}

// Inertia keeps the flag for the rest of the test once a page sets it, so each case asks for one page.
dataset('pages with a secret', [
    'API tokens' => 'settings.api-tokens.index',
    'webhooks' => 'settings.webhooks.index',
    'integrations' => 'settings.integrations.index',
    'calendar subscription' => 'settings.calendar-subscription.edit',
    'calendar' => 'calendar',
]);

test('a page with a secret, a token or an address with one in it, keeps it encrypted in the history of a browser that can encrypt', function (string $page, string $origin) {
    expect(encryptsHistory($origin.route($page, absolute: false)))->toBeTrue();
})->with('pages with a secret')->with([
    'HTTPS' => 'https://tracker.example.com',
    'localhost' => 'http://localhost',
]);

test('over plain HTTP from another computer the page stays out of encryption, which the browser cannot do there', function (string $page, string $origin) {
    expect(encryptsHistory($origin.route($page, absolute: false)))->toBeFalse();
})->with('pages with a secret')->with([
    'a home network address' => 'http://192.168.1.20:8080',
    'a name' => 'http://tracker.example.com',
]);

test('a page without a secret is not encrypted', function () {
    expect(encryptsHistory('https://tracker.example.com'.route('settings.profile.edit', absolute: false)))->toBeFalse();
});
