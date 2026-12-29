<?php

use App\Exceptions\WatchCycleChanged;
use App\Library\Data\ExpectedCycle;
use App\Models\WatchCycle;

test('cycle confirmations match the number and any supplied identity', function () {
    $active = new WatchCycle(['id' => 8, 'number' => 2]);

    (new ExpectedCycle(1))->verify(null);
    (new ExpectedCycle(2))->verify($active);
    (new ExpectedCycle(2, 8))->verify($active);

    expect(fn () => (new ExpectedCycle(1, 8))->verify(null))->toThrow(WatchCycleChanged::class);
    expect(fn () => (new ExpectedCycle(2))->verify(null))->toThrow(WatchCycleChanged::class);
    expect(fn () => (new ExpectedCycle(2, 7))->verify($active))->toThrow(WatchCycleChanged::class);
    expect(fn () => (new ExpectedCycle(3, 8))->verify($active))->toThrow(WatchCycleChanged::class);
});
