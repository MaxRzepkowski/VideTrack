<?php

use App\Notifications\Channels\DigestRun;
use Tests\TestCase;

uses(TestCase::class);

test('a digest run says what became of every channel, in the language of the instance', function (string $locale, string $summary) {
    app()->setLocale($locale);
    $run = new DigestRun;
    [$run->sent, $run->failed, $run->empty, $run->done, $run->waiting] = [1, 2, 3, 4, 5];

    expect($run->summary())->toBe($summary);
})->with([
    'English' => ['en', 'Digests sent: 1, failed: 2, nothing new: 3, already covered today: 4, waiting for 08:00 in their time zone: 5.'],
    'Polish' => ['pl', 'Wysłane przeglądy: 1, nieudane: 2, bez nowości: 3, już dziś obsłużone: 4, czekające na 08:00 w swojej strefie czasowej: 5.'],
]);
