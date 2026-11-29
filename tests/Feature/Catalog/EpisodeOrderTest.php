<?php

use App\Catalog\EpisodeOrder;
use App\Models\MediaItem;

test('an episode sits between the ones before and after it, across seasons, and a special outside the order', function () {
    $show = makeShowTree([1 => ['2020-01-01', '2020-01-08'], 2 => ['2021-01-01']]);
    $special = MediaItem::factory()->episode(MediaItem::factory()->season($show, 0)->create(), 1)->create();
    $order = app(EpisodeOrder::class);

    expect($order->around(episodeOf($show, 1, 1)))->toBe(['before' => null, 'after' => episodeOf($show, 1, 2)->id])
        ->and($order->around(episodeOf($show, 1, 2)))->toBe(['before' => episodeOf($show, 1, 1)->id, 'after' => episodeOf($show, 2, 1)->id])
        ->and($order->around(episodeOf($show, 2, 1)))->toBe(['before' => episodeOf($show, 1, 2)->id, 'after' => null])
        ->and($order->around($special))->toBe(['before' => null, 'after' => null]);
});
