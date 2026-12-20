<?php

use App\Catalog\Creators\SelfAppearance;

test('every UI language knows how its credits say "as themselves"', function () {
    expect(array_keys(SelfAppearance::SELF_ROLE_PHRASES))->toEqualCanonicalizing(config('tracker.supported_locales'));
});
