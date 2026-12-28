<?php

use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\MediaEvent;
use App\Tasks\Backups\AfterRestore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('a restore keeps an instant receipt only for the same channel, owner and notification', function (string $change) {
    migratedScratchDatabase('restored-channel');
    $restored = DB::connection('scratch');
    $owner = User::factory()->connection('scratch')->create();
    $another = User::factory()->connection('scratch')->create();
    $channel = NotificationChannel::factory()->connection('scratch')->for($owner)->instant()->create();
    $id = (string) Str::uuid();
    $receipt = ['notification_channel_id' => $channel->id, 'notification_id' => $id];

    $replaced = scratchLocation('replaced-channel');
    $restored->statement('VACUUM INTO ?', [$replaced]);
    $later = DB::connectUsing('later', ['driver' => 'sqlite', 'database' => $replaced], force: true);
    $later->table('notifications')->insert([
        'id' => $id, 'type' => MediaEvent::class, 'notifiable_type' => $owner->getMorphClass(),
        'notifiable_id' => $owner->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $later->table('notification_channel_deliveries')->insert($receipt);
    DB::purge('later');

    match ($change) {
        'different owner' => $channel->update(['user_id' => $another->id]),
        'different account' => $restored->table('users')->where('id', $owner->id)->update(['created_at' => now()->subDay()]),
        'different channel' => $channel->update(['created_at' => now()->subDay()]),
        'missing channel' => $channel->delete(),
        'same' => null,
    };

    app(AfterRestore::class)->settle('scratch', $replaced);
    app(AfterRestore::class)->settle('scratch', $replaced);

    $receipts = $restored->table('notification_channel_deliveries');
    expect($receipts->count())->toBe($change === 'same' ? 1 : 0);
    if ($change === 'same') {
        expect($receipts->where($receipt)->whereNull('pending_at')->exists())->toBeTrue();
    }
})->with(['same', 'different account', 'different owner', 'different channel', 'missing channel']);
