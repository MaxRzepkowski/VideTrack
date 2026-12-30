<?php

use Tests\Support\HistorySequence;

test('a seed repeats both event times and delivery order independently of earlier draws', function () {
    $sequence = HistorySequence::generate(42);
    expect(HistorySequence::generate(43))->not->toBe($sequence)
        ->and(HistorySequence::generate(42))->toBe($sequence)
        ->and(array_column($sequence, 'delivery'))->toBe(range(1, count($sequence)));
});

test('reducing a replay preserves delivery stamps and rejects a different failure', function () {
    $steps = HistorySequence::generate(42);
    $failure = function (array $candidate): ?string {
        $titles = array_column($candidate, 'title');
        if (count(array_keys($titles, 'movie')) === 2) {
            return 'duplicate';
        }

        return in_array('game', $titles, true) ? 'lost increment' : null;
    };

    $reduced = HistorySequence::reduce($steps, fn (array $candidate) => $failure($candidate) === $failure($steps));
    expect($reduced)->toBe(array_values(array_filter($steps, fn (array $step) => $step['title'] === 'movie')));
});
