<?php

use App\Models\User;
use App\Notifications\MediaEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

test('the line of creators in a stored card becomes a list of one, and a list a line on the way back', function () {
    $user = User::factory()->create();
    $user->notify(new MediaEvent(premiereEvent()));
    $id = $user->notifications()->firstOrFail()->id;

    $store = fn (mixed $followedVia) => DB::table('notifications')->where('id', $id)->update(['data' => json_encode([
        'media' => ['title' => 'Say "followedVia": it', 'extra' => ['followedVia' => $followedVia, 'none' => new stdClass]],
        'items' => [['extra' => ['followedVia' => $followedVia]]],
    ])]);
    $stored = fn (): mixed => DB::table('notifications')->where('id', $id)->value('data');

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_26_000001_list_the_creators_in_stored_notifications.php');

    $line = 'Zoë "Z" Doe, Studio, Inc.';
    $store($line);
    $before = $stored();
    $migration->up();
    $after = $stored();

    $store([$line]);
    expect($after)->toBe($stored());

    // Run again, it finds nothing left to do.
    $migration->up();
    expect($stored())->toBe($after);

    $migration->down();
    expect($stored())->toBe($before);

    $store(['Alex Doe', 'Studio, Inc.']);
    $migration->down();
    $joined = $stored();
    $store('Alex Doe, Studio, Inc.');
    expect($joined)->toBe($stored());
});
