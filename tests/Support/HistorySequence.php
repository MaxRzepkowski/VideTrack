<?php

namespace Tests\Support;

use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class HistorySequence
{
    /** @return list<array{user: int, title: string, value: int, delivery: int}> */
    public static function generate(int $seed): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $viewer = $random->getInt(0, 1);
        $reader = 1 - $viewer;

        // Values for viewings are minutes before the frozen clock. Two reports
        // describe one movie, two clicks describe two viewings of the pilot.
        $movie = ['user' => $viewer, 'title' => 'movie', 'value' => $random->getInt(1, 120)];
        $steps = [$movie, $movie];
        foreach (['pilot', 'pilot', 'finale', 'book', 'game', 'game'] as $title) {
            $steps[] = [
                'user' => $title === 'pilot' ? $reader : $random->getInt(0, 1),
                'title' => $title,
                'value' => $random->getInt(1, 180),
            ];
        }

        $steps = $random->shuffleArray($steps);
        foreach ($steps as $index => $step) {
            // Keep the original delivery time even when reducing a failure.
            $steps[$index]['delivery'] = $index + 1;
        }

        return $steps;
    }

    /**
     * Restart after every successful removal. An earlier command may only
     * become redundant once a later one has gone.
     *
     * @template T
     *
     * @param  list<T>  $steps
     * @param  Closure(list<T>): bool  $reproduces
     * @return list<T>
     */
    public static function reduce(array $steps, Closure $reproduces): array
    {
        for ($i = 0; $i < count($steps);) {
            $candidate = $steps;
            array_splice($candidate, $i, 1);
            if ($reproduces($candidate)) {
                $steps = $candidate;
                $i = 0;
            } else {
                $i++;
            }
        }

        return $steps;
    }
}
