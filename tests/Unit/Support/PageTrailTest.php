<?php

use App\Support\PageTrail;
use App\Support\ServiceRejected;

test('the way goes on while each page points somewhere new', function () {
    $trail = new PageTrail('Tracker', PageTrailRefusal::class);

    expect($trail->goesOn('page-2', 10))->toBeTrue()
        ->and($trail->goesOn('page-3', 10))->toBeTrue()
        ->and($trail->goesOn(null, 10))->toBeFalse()
        ->and($trail->goesOn(null, 0))->toBeFalse();
});

test('a page pointing back to one already sent, or an empty page pointing on, is the service going nowhere', function (Closure $walk) {
    expect(fn () => $walk(new PageTrail('Tracker', PageTrailRefusal::class)))
        ->toThrow(fn (PageTrailRefusal $e) => expect($e->key())->toBe('import.service_sent_nothing_new')
            ->and($e->context())->toBe(['service' => 'Tracker']));
})->with([
    'the same cursor twice' => [function (PageTrail $trail): void {
        $trail->goesOn('page-2', 10);
        $trail->goesOn('page-2', 10);
    }],
    'an empty page with a next one' => [fn (PageTrail $trail) => $trail->goesOn('page-2', 0)],
]);

final class PageTrailRefusal extends ServiceRejected {}
