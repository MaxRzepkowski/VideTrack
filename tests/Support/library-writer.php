<?php

use App\Actions\Library\LogProgress;
use App\Actions\Scrobble\ApplyScrobbleEvent;
use App\Catalog\MediaKind;
use App\Integrations\Scrobble\Data\ScrobbleEvent;
use App\Integrations\Scrobble\ScrobbleEventKind;
use App\Models\MediaItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $gate, $minutes, $time] = $argv;
$database = getenv('DB_DATABASE');
if (getenv('APP_ENV') !== 'testing' || ! str_starts_with($database, sys_get_temp_dir().'/writer-') || ! is_file($database)) {
    throw new LogicException('A scratch database is required.');
}

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Http::preventStrayRequests();
if (DB::connection()->getDatabaseName() !== $database) {
    throw new LogicException('Unexpected database connection.');
}

Date::setTestNow($time);
$user = User::query()->sole();
$item = MediaItem::query()->sole();
$barrier = fopen($gate, 'r');
fwrite(STDOUT, "ready\n");
if (! flock($barrier, LOCK_SH)) {
    throw new RuntimeException('Cannot join the writers.');
}

if ($minutes > 0) {
    app(LogProgress::class)->execute($user, $item, (int) $minutes, null);
} else {
    $event = new ScrobbleEvent(ScrobbleEventKind::Complete, MediaKind::Movie, [], occurredAt: CarbonImmutable::now());
    app(ApplyScrobbleEvent::class)->execute($user, $item, $event);
}
