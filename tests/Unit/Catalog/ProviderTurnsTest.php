<?php

use App\Catalog\ProviderBusy;
use App\Catalog\ProviderHealth;
use App\Catalog\ProviderKeyRejected;
use App\Catalog\ProviderRegistry;
use App\Catalog\ProviderTurns;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class);

function refuseKeyOf(string $provider): void
{
    try {
        app(ProviderHealth::class)->watch($provider, fn () => throw new ProviderKeyRejected('Refused.'));
    } catch (ProviderKeyRejected) {
        // The state is what the test needs.
    }
}

function turnsPatientFor(int $seconds): ProviderTurns
{
    return new ProviderTurns(app(ProviderHealth::class), $seconds);
}

/** Answers "done" after asking to be waited out so many times. */
function busyFor(int $times, int $seconds): Closure
{
    return function () use (&$times, $seconds): string {
        return $times-- > 0 ? throw new ProviderBusy('Busy.', $seconds) : 'done';
    };
}

test('a provider that answers is never left unasked', function () {
    $turns = turnsPatientFor(20);

    expect($turns->skips('tmdb'))->toBeFalse()
        ->and($turns->lines(app(ProviderRegistry::class)))->toBe([]);
});

test('a refused provider is left unasked and said once, however many items it had', function () {
    refuseKeyOf('tmdb');
    $turns = turnsPatientFor(20);

    expect($turns->skips('tmdb'))->toBeTrue()
        ->and($turns->skips('tmdb'))->toBeTrue()
        ->and($turns->skips('igdb'))->toBeFalse()
        ->and($turns->lines(app(ProviderRegistry::class)))->toBe(["TMDB: 2 left unasked, it refuses the instance's key."]);
});

test('a key refused mid-run stops the asking from then on', function () {
    $turns = turnsPatientFor(20);

    expect($turns->skips('tmdb'))->toBeFalse();

    refuseKeyOf('tmdb');

    expect($turns->skips('tmdb'))->toBeTrue();
});

test('a short wait is slept through and the item asked again', function () {
    Sleep::fake();
    $turns = turnsPatientFor(20);

    expect($turns->ask('tmdb', busyFor(2, 10)))->toBe('done')
        ->and($turns->skips('tmdb'))->toBeFalse()
        ->and($turns->lines(app(ProviderRegistry::class)))->toBe([]);

    Sleep::assertSequence([Sleep::for(10)->seconds(), Sleep::for(10)->seconds()]);
});

test('a provider asking for a longer wait is left alone until then, others carry on, and it is said once', function () {
    Sleep::fake();
    $turns = turnsPatientFor(20);

    expect(fn () => $turns->ask('tmdb', busyFor(1, 21)))->toThrow(ProviderBusy::class)
        ->and($turns->skips('tmdb'))->toBeTrue()
        ->and($turns->skips('igdb'))->toBeFalse()
        ->and($turns->lines(app(ProviderRegistry::class)))->toBe(['TMDB: it asked to be waited out, the rest is left for the next run.']);

    Sleep::assertNeverSlept();
    $this->travel(21)->seconds();

    expect($turns->skips('tmdb'))->toBeFalse();
});

test('a question asked again and again is given up, and the next one starts its count afresh', function () {
    Sleep::fake();
    $turns = turnsPatientFor(100);

    expect($turns->ask('tmdb', busyFor(ProviderTurns::MOST_WAITS, 1)))->toBe('done')
        ->and($turns->ask('tmdb', busyFor(ProviderTurns::MOST_WAITS, 1)))->toBe('done')
        ->and(fn () => $turns->ask('tmdb', busyFor(ProviderTurns::MOST_WAITS + 1, 1)))->toThrow(ProviderBusy::class)
        ->and($turns->skips('tmdb'))->toBeTrue();

    Sleep::assertSleptTimes(3 * ProviderTurns::MOST_WAITS);
});

test('every wait of the run comes out of one patience, whichever provider asks for it', function () {
    Sleep::fake();
    $turns = turnsPatientFor(20);

    expect($turns->ask('tmdb', busyFor(1, 12)))->toBe('done')
        ->and(fn () => $turns->ask('igdb', busyFor(1, 9)))->toThrow(ProviderBusy::class)
        ->and($turns->ask('mal', busyFor(1, 8)))->toBe('done');

    Sleep::assertSequence([Sleep::for(12)->seconds(), Sleep::for(8)->seconds()]);
});
