<?php

use Illuminate\Support\Env;

/** The tracker's settings as an instance with this one variable set reads them. */
function trackerConfigWith(string $variable, string $value): array
{
    return configFileWith('tracker', $variable, $value);
}

/** One file of the settings as an instance with this one variable reads it; null for a variable that is not there. */
function configFileWith(string $file, string $variable, ?string $value): array
{
    $environment = Env::getRepository();
    $before = $environment->get($variable);
    $value === null ? $environment->clear($variable) : $environment->set($variable, $value);

    try {
        return require config_path("{$file}.php");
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

test('a variable left blank means what one that is not there does', function (string $file, string $variable, string $setting) {
    $unset = data_get(configFileWith($file, $variable, null), $setting);

    expect(data_get(configFileWith($file, $variable, ''), $setting))->toBe($unset);
})->with([
    'a rate limit' => ['tracker', 'API_RATE_LIMIT_PER_MINUTE', 'rate_limits.api'],
    'a retention' => ['tracker', 'SCROBBLE_DELIVERY_RETENTION_DAYS', 'retention.webhook_deliveries_days'],
    'the backups' => ['tracker', 'BACKUPS_ENABLED', 'backups.enabled'],
    'signing in with a password' => ['tracker', 'PASSWORD_LOGIN_ENABLED', 'auth.password_login'],
    'the open sign-up' => ['tracker', 'REGISTRATION_ENABLED', 'registration_enabled'],
    'the language' => ['tracker', 'DEFAULT_LOCALE', 'default_locale'],
    'the time zone' => ['app', 'APP_TIMEZONE', 'timezone'],
    'how long a session lasts' => ['session', 'SESSION_LIFETIME', 'lifetime'],
    'the secure cookie' => ['session', 'SESSION_SECURE_COOKIE', 'secure'],
    'the mailer' => ['mail', 'MAIL_MAILER', 'default'],
    'the sender' => ['mail', 'MAIL_FROM_ADDRESS', 'from.address'],
]);

test('a cookie said not to be secure is not, on an https address too', function () {
    expect(configFileWith('session', 'SESSION_SECURE_COOKIE', 'false')['secure'])->toBeFalse();
});

test('a zero written out stays a zero', function () {
    expect(trackerConfigWith('SCROBBLE_DEDUP_WINDOW_HOURS', '0')['scrobble']['dedup_window_hours'])->toBe(0);
});
