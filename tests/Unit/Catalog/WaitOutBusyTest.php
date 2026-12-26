<?php

use App\Catalog\ProviderBusy;
use App\Catalog\WaitOutBusy;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class);

test('a wait the caller affords is slept through and the question asked again', function () {
    Sleep::fake();
    $waits = [20, 5];
    $asked = 0;

    $answer = WaitOutBusy::ask(
        function () use (&$waits, &$asked): string {
            $asked++;

            return $waits === [] ? 'done' : throw new ProviderBusy('Busy.', array_shift($waits));
        },
        fn (ProviderBusy $busy): bool => true,
    );

    expect($answer)->toBe('done')->and($asked)->toBe(3);
    Sleep::assertSequence([Sleep::for(20)->seconds(), Sleep::for(5)->seconds()]);
});

test('a wait the caller cannot afford reaches it, the waits already slept counted', function () {
    Sleep::fake();
    $counted = [];

    $affords = function (ProviderBusy $busy, int $waits) use (&$counted): bool {
        $counted[] = $waits;

        return $waits < 2;
    };

    expect(fn () => WaitOutBusy::ask(fn () => throw new ProviderBusy('Busy.', 7), $affords))->toThrow(ProviderBusy::class);

    expect($counted)->toBe([0, 1, 2]);
    Sleep::assertSleptTimes(2);
});
