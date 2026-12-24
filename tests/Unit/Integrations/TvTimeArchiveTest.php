<?php

use App\Integrations\TvTime\TvTimeArchive;

test('a row without an epoch names the same moment as the epoch beside it, whatever the instance\'s zone', function () {
    $row = ['created_at' => '2016-08-10 16:48:22'];

    onClock('Europe/Warsaw', fn () => expect(TvTimeArchive::watchedAt($row)?->equalTo(TvTimeArchive::watchedAt([...$row, 'watch_date_range_key' => 'watch-date-1470847702'])))->toBeTrue());
});
