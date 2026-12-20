<?php

use App\Support\TitleOrder;

test("titles sort as the reader's language has them, case aside", function () {
    $titles = ['Zorro', 'Żywot Briana', 'łódź', 'Ludzie', 'Akademia'];

    usort($titles, fn (string $a, string $b): int => TitleOrder::key($a, 'pl') <=> TitleOrder::key($b, 'pl'));

    expect($titles)->toBe(['Akademia', 'Ludzie', 'łódź', 'Zorro', 'Żywot Briana']);
});
