<?php

use App\Models\MediaItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

test('two writers see the same committed starting point and keep each intent once', function (array $increments) {
    enableGamesModule();
    migratedScratchDatabase('writer-');
    $file = DB::connection('scratch')->getDatabaseName();
    $gate = scratchPath('writers');
    $barrier = fopen($gate, 'r');
    $workers = [];
    $original = DB::getDefaultConnection();

    try {
        expect(flock($barrier, LOCK_EX))->toBeTrue();
        DB::setDefaultConnection('scratch');
        User::factory()->create();
        $game = array_sum($increments) > 0;
        $item = $game ? MediaItem::factory()->game() : MediaItem::factory()->movie();
        $item->create();
        DB::purge('scratch');

        foreach ($increments as $minutes) {
            $worker = new Process([PHP_BINARY, base_path('tests/Support/library-writer.php'), $gate, (string) $minutes, now()->toDateTimeString()], base_path(), [
                'APP_ENV' => 'testing', 'APP_TIMEZONE' => 'UTC', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file,
                'DB_URL' => '', 'LOG_CHANNEL' => 'null', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
                'IGDB_CLIENT_ID' => 'testing-id', 'IGDB_CLIENT_SECRET' => 'testing-secret',
            ]);
            $workers[] = $worker;
            $worker->start();
        }

        // Hold both processes after their reads and release them together.
        foreach ($workers as $worker) {
            $ready = str_contains($worker->getOutput(), "ready\n") || $worker->waitUntil(fn ($type, $output) => $output === "ready\n");
            expect($ready)->toBeTrue($worker->getErrorOutput().$worker->getOutput());
        }
        flock($barrier, LOCK_UN);
        foreach ($workers as $worker) {
            expect($worker->wait())->toBe(0, $worker->getErrorOutput().$worker->getOutput());
        }

        $entry = DB::table('library_entries')->sole();
        if ($game) {
            expect(DB::table('media_user_states')->sole()->progress)->toBe(array_sum($increments))
                ->and($entry->progress)->toBe(array_sum($increments));
        } else {
            expect(DB::table('plays')->sole()->watched_at)->toBe(now()->toDateTimeString())
                ->and($entry->plays)->toBe(1);
        }
        assertProjectionMatchesHistory();
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
        fclose($barrier);
        DB::setDefaultConnection($original);
        DB::purge('scratch');
    }
})->with(['two game sessions' => [[17, 26]], 'the same movie report' => [[0, 0]]]);
