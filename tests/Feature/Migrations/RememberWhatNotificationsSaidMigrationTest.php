<?php

use App\Models\NotificationMemory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** A notification as the schema before the memory kept it: its key in a column of its own. */
function keptNotification(User $user, string $key, string $at): void
{
    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(), 'type' => 'media-event', 'dedup_key' => $key, 'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id, 'data' => json_encode(['key' => $key]), 'created_at' => $at, 'updated_at' => $at,
    ]);
}

function rememberWhatWasSaid(): void
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_20_000003_remember_what_notifications_said.php');
    $migration->up();
}

beforeEach(function () {
    Schema::table('notifications', fn (Blueprint $table) => $table->string('dedup_key')->nullable());
});

test('what the inbox said is remembered: facts by key, a date and a status by the latest said', function () {
    $user = User::factory()->create();
    keptNotification($user, 'premiere:movie:603', '2026-09-01 08:00:00');
    keptNotification($user, 'date_changed:movie:438631:2027-05-01', '2026-09-02 08:00:00');
    keptNotification($user, 'date_changed:movie:438631:2027-03-01', '2026-09-03 08:00:00');
    keptNotification($user, 'date_changed:game:5000:2027-12-31:year', '2026-09-04 08:00:00');
    keptNotification($user, 'show_status:show:1399:ended', '2026-09-05 08:00:00');
    keptNotification($user, 'released:movie:603:2026-09-06', '2026-09-06 08:00:00');

    rememberWhatWasSaid();

    expect(NotificationMemory::query()->where('user_id', $user->id)->orderBy('key')->get(['key', 'value'])->toArray())->toBe([
        ['key' => 'date_changed:game:5000', 'value' => 'date_changed:game:5000:2027-12-31:year'],
        ['key' => 'date_changed:movie:438631', 'value' => 'date_changed:movie:438631:2027-03-01'],
        ['key' => 'premiere:movie:603', 'value' => null],
        ['key' => 'released:movie:603:2026-09-06', 'value' => null],
        ['key' => 'show_status:show:1399', 'value' => 'show_status:show:1399:ended'],
    ]);

    // A day's release is forgotten when the inbox would let it go; the rest stays.
    $forgetAt = NotificationMemory::query()->whereNotNull('forget_at')->pluck('forget_at', 'key')->map(fn (?Carbon $at): ?string => $at?->toDateString())->all();
    expect($forgetAt)->toBe(['released:movie:603:2026-09-06' => CarbonImmutable::parse('2026-09-06')->addDays(config()->integer('tracker.retention.notifications_days'))->toDateString()]);
});

test('an instance without notifications has nothing to remember', function () {
    rememberWhatWasSaid();

    expect(NotificationMemory::query()->count())->toBe(0);
});
