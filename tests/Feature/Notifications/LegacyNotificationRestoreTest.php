<?php

use App\Actions\Media\SendMediaNotification;
use App\Models\NotificationMemory;
use App\Models\User;
use App\Notifications\MediaEvent;
use App\Tasks\Backups\AfterRestore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Cross just the notification schema boundary on the isolated database. */
function changeInboxSchema(bool $legacy): void
{
    $migrations = [
        '2026_12_20_000002_create_notification_memory_table',
        '2026_12_20_000003_remember_what_notifications_said',
        '2026_12_20_000004_drop_dedup_key_from_notifications',
    ];

    foreach ($legacy ? array_reverse($migrations) : $migrations as $name) {
        $migration = require database_path("migrations/{$name}.php");
        $legacy ? $migration->down() : $migration->up();
    }
}

test('releases and the latest topic values survive a restore across inbox schemas', function (bool $legacyBackup) {
    migratedScratchDatabase('legacy-inbox');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('scratch');

    try {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $event = premiereEvent();
        if ($legacyBackup) {
            changeInboxSchema(true);
        } else {
            NotificationMemory::query()->create([
                'user_id' => $user->id, 'key' => 'show_status:show:1', 'value' => 'show_status:show:1:ended', 'said_at' => now()->subHour(),
            ]);
        }
        $backup = scratchDirectory('legacy-inbox').'/restored.sqlite';
        DB::statement('VACUUM INTO ?', [$backup]);
        changeInboxSchema(! $legacyBackup);
        $other->forceFill(['created_at' => now()->subDay()])->save();

        $rows = [];
        foreach ([
            [$user, $event->key, 7],
            [$user, 'date_changed:movie:1:2027-01-01', 8],
            [$user, 'date_changed:movie:1:2027-04-01:quarter', 9],
            [$user, 'show_status:show:1:running', $legacyBackup ? 10 : null],
            [$other, 'show_status:show:2:running', 11],
        ] as [$account, $key, $hour]) {
            $rows[] = [
                'id' => (string) Str::uuid7(), 'type' => MediaEvent::class,
                'notifiable_id' => $account->id, 'notifiable_type' => $account->getMorphClass(),
                'data' => json_encode($key === $event->key ? $event->toStored() : ['key' => $key]),
                'created_at' => $hour === null ? null : now()->setTime($hour, 0), 'updated_at' => now(),
                ...($legacyBackup ? [] : ['dedup_key' => $key]),
            ];
        }
        DB::table('notifications')->insert($rows);
        $replaced = DB::connection()->getDatabaseName();
        DB::purge('scratch');
        config(['database.connections.scratch.database' => $backup]);

        app(AfterRestore::class)->settle('scratch', $replaced);
        if ($legacyBackup) {
            changeInboxSchema(false);
        }

        expect(Schema::hasColumn('notifications', 'dedup_key'))->toBeFalse()
            ->and($user->notifications()->count())->toBe(4)
            ->and($other->notifications()->count())->toBe(0)
            ->and(app(SendMediaNotification::class)->execute($user, $event))->toBeFalse()
            ->and(NotificationMemory::query()->count())->toBe(3)
            ->and(NotificationMemory::query()->where('key', 'date_changed:movie:1')->sole()->value)->toBe('date_changed:movie:1:2027-04-01:quarter')
            ->and(NotificationMemory::query()->where('key', 'show_status:show:1')->sole()->value)->toBe($legacyBackup ? 'show_status:show:1:running' : 'show_status:show:1:ended')
            ->and(NotificationMemory::query()->where('key', $event->key)->sole()->forget_at->equalTo(now()->setTime(7, 0)->addDays(config()->integer('tracker.retention.notifications_days'))))->toBeTrue();
    } finally {
        DB::setDefaultConnection($default);
    }
})->with(['older backup' => true, 'older replaced database' => false]);

test('a large legacy inbox remembers usable keys in batches, even when one field is missing', function () {
    migratedScratchDatabase('legacy-inbox');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('scratch');

    try {
        $user = User::factory()->create();
        $backup = scratchDirectory('legacy-inbox').'/restored.sqlite';
        DB::statement('VACUUM INTO ?', [$backup]);
        changeInboxSchema(true);

        $row = fn (?string $key, array $data = []) => [
            'id' => (string) Str::uuid7(), 'type' => MediaEvent::class,
            'notifiable_id' => $user->id, 'notifiable_type' => $user->getMorphClass(),
            'data' => json_encode($data), 'dedup_key' => $key, 'created_at' => now(), 'updated_at' => now(),
        ];
        $rows = [$row(null), $row(null, ['key' => 42]), $row(null, ['key' => 'premiere:movie:0'])];
        foreach (range(1, 200) as $id) {
            $rows[] = $row("premiere:movie:{$id}");
        }
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table('notifications')->insert($batch);
        }
        $replaced = DB::connection()->getDatabaseName();
        DB::purge('scratch');
        config(['database.connections.scratch.database' => $backup]);

        $queries = queriesRunBy(fn () => app(AfterRestore::class)->settle('scratch', $replaced));
        $writes = collect($queries)->filter(fn ($query) => str_starts_with($query->sql, 'INSERT INTO notification_memory'));

        expect($writes->count())->toBeLessThanOrEqual(2)
            ->and(NotificationMemory::query()->count())->toBe(201)
            ->and(NotificationMemory::query()->where('key', 'premiere:movie:0')->exists())->toBeTrue();
    } finally {
        DB::setDefaultConnection($default);
    }
});

test('a topic that changes back keeps every notification and the final word across an older backup', function (bool $firstInBackup) {
    migratedScratchDatabase('repeating-topic');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('scratch');

    try {
        $user = User::factory()->create();
        $other = User::factory()->create();
        changeInboxSchema(true);
        expect(Schema::hasIndex('notifications', ['notifiable_type', 'notifiable_id', 'dedup_key'], 'unique'))->toBeTrue();

        $ended = 'show_status:show:1:ended';
        $running = 'show_status:show:1:running';
        $row = fn (User $owner, string $key, int $hour) => [
            'id' => (string) Str::uuid7(), 'type' => MediaEvent::class,
            'notifiable_id' => $owner->id, 'notifiable_type' => $owner->getMorphClass(),
            'data' => json_encode(['key' => $key]), 'created_at' => now()->setTime($hour, 0), 'updated_at' => now(),
        ];
        $first = $row($user, $ended, 7);
        $second = $row($user, $running, 8);
        $last = $row($user, $ended, 9);
        $otherRow = $row($other, $ended, 10);
        DB::table('notifications')->insert([...$otherRow, 'dedup_key' => $ended]);
        if ($firstInBackup) {
            DB::table('notifications')->insert([...$first, 'dedup_key' => $ended]);
        }

        $backup = scratchDirectory('legacy-inbox').'/restored.sqlite';
        DB::statement('VACUUM INTO ?', [$backup]);
        changeInboxSchema(false);
        $other->forceFill(['created_at' => now()->subDay()])->save();
        DB::table('notifications')->insert([$last, $second, $row($other, $ended, 11)]);
        if (! $firstInBackup) {
            DB::table('notifications')->insert($first);
        }

        $replaced = DB::connection()->getDatabaseName();
        DB::purge('scratch');
        config(['database.connections.scratch.database' => $backup]);
        app(AfterRestore::class)->settle('scratch', $replaced);

        expect($user->notifications()->reorder('created_at')->pluck('dedup_key', 'id')->all())->toBe([
            $first['id'] => null, $second['id'] => $running, $last['id'] => $ended,
        ])->and($other->notifications()->pluck('dedup_key', 'id')->all())->toBe([$otherRow['id'] => $ended]);

        changeInboxSchema(false);
        $topic = NotificationMemory::query()->where('user_id', $user->id)->sole();
        expect($topic->value)->toBe($ended)
            ->and($topic->said_at->hour)->toBe(9)
            ->and($user->notifications()->count())->toBe(3);
    } finally {
        DB::setDefaultConnection($default);
    }
})->with(['first status in the backup' => true, 'all statuses since the backup' => false]);
