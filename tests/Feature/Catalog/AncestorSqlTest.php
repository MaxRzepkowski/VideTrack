<?php

use App\Catalog\AncestorSql;
use App\Catalog\MediaTypeRegistry;

test('every hierarchy the registry defines fits in the two joins of the ancestor SQL', function () {
    $types = app(MediaTypeRegistry::class);

    foreach ($types->all() as $type) {
        $levels = 1;

        for ($child = $type->childType; $child !== null; $child = $types->get($child)->childType) {
            $levels++;
        }

        expect($levels)->toBeLessThanOrEqual(count(AncestorSql::levels('id')));
    }
});
