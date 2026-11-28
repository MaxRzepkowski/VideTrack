<?php

namespace App\Integrations\Nuvio;

use App\Integrations\Connections\ConnectionRegistry;
use App\Integrations\Import\ImportSourceRegistry;
use App\Integrations\WatchApps\WatchAppRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Nuvio, through its documented public API and the links its apps open:
 * nothing of ours to set up.
 */
final class NuvioServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(ImportSourceRegistry::class, fn (ImportSourceRegistry $sources) => $sources->register(NuvioSource::CODE, NuvioSource::class));
        $this->callAfterResolving(ConnectionRegistry::class, fn (ConnectionRegistry $services) => $services->register(NuvioService::CODE, NuvioService::class));
        $this->callAfterResolving(WatchAppRegistry::class, fn (WatchAppRegistry $apps) => $apps->register(NuvioApp::CODE, NuvioApp::class));
    }
}
