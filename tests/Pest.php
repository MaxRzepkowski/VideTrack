<?php

use App\Integrations\Connections\HostResolver;
use App\Integrations\Connections\ServerNetworks;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeHostResolver;
use Tests\Fakes\FakeServerNetworks;
use Tests\TestCase;

// Every Feature test: a fresh database, no real service, one frozen instant,
// and the library projection checked against the history it came from.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // No test reaches a real service: a URL without a fake fails the test
    // instead of going out. Laravel sends unmatched requests for real, so a
    // forgotten fake would hit a provider with a dummy key on every run: the
    // burst of 401s that gets an address banned.
    ->beforeEach(function () {
        Http::preventStrayRequests();
        // Not even where the code would log the failure and carry on.
        app(ExceptionHandler::class)->reportable(fn (StrayRequestException $e) => throw $e);
        resetFakes();
        // Nor DNS: a connect form's address resolves from a fixed table.
        app()->instance(HostResolver::class, new FakeHostResolver);
        // Nor the machine's interfaces: the server stands in a fixed network.
        app()->instance(ServerNetworks::class, new FakeServerNetworks);
        // Nor the files of the cache a running instance keeps: the night's
        // clean-up would sweep them, and a lock taken on the file store would
        // land among them.
        config([
            'cache.stores.file.path' => scratchLocation('cache'),
            'cache.stores.file.lock_path' => scratchLocation('cache-locks'),
        ]);
        // Nor its backups: an account a test deletes takes its backups with it.
        config(['tracker.backups.directory' => scratchLocation('backups')]);
        // Nor its private files: an upload a test queues and never runs
        // would stay among the instance's, and the night's clean-up of
        // imports' files would sweep the instance's own.
        config(['filesystems.disks.local.root' => scratchLocation('local')]);
        // Nor the front-end build: a page renders without a running Vite or
        // a built manifest, as on a fresh clone or in CI.
        $this->withoutVite();
        // Every test runs at the same instant: a fixture date that is
        // "upcoming" stays upcoming, and nothing flips at midnight. A test
        // that needs another moment travels from here.
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00'));
        // Nobody waits for real: a sleep (a provider's rate window, a retry)
        // moves the frozen clock on by its length instead.
        Sleep::fake(syncWithCarbon: true);
    })
    ->afterEach(function () {
        removeScratch();
        assertProjectionMatchesHistory();
    })
    ->in('Feature');

pest()->afterEach(fn () => removeScratch())->in('Unit');

/*
|--------------------------------------------------------------------------
| Shared helpers
|--------------------------------------------------------------------------
|
| Helpers more than one test file needs live in tests/Support, one file per
| topic. A helper only one file needs stays in that file.
|
*/

require_once __DIR__.'/Support/accounts.php';
require_once __DIR__.'/Support/api.php';
require_once __DIR__.'/Support/anime.php';
require_once __DIR__.'/Support/channels.php';
require_once __DIR__.'/Support/collections.php';
require_once __DIR__.'/Support/fakes.php';
require_once __DIR__.'/Support/feeds.php';
require_once __DIR__.'/Support/files.php';
require_once __DIR__.'/Support/fixtures.php';
require_once __DIR__.'/Support/golden.php';
require_once __DIR__.'/Support/modules.php';
require_once __DIR__.'/Support/lang.php';
require_once __DIR__.'/Support/library.php';
require_once __DIR__.'/Support/locales.php';
require_once __DIR__.'/Support/notifications.php';
require_once __DIR__.'/Support/pages.php';
require_once __DIR__.'/Support/webhooks.php';
require_once __DIR__.'/Support/webpush.php';
require_once __DIR__.'/Support/integrations.php';
require_once __DIR__.'/Support/providers.php';
require_once __DIR__.'/Support/queries.php';
require_once __DIR__.'/Support/tasks.php';
require_once __DIR__.'/Support/suggestions.php';
require_once __DIR__.'/Support/time.php';
