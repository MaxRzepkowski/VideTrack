<?php

namespace App\Integrations\Stremio;

use App\Integrations\WatchApps\WatchAppRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Stremio, through the links its app and its web app open: nothing to set up.
 */
final class StremioServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(WatchAppRegistry::class, function (WatchAppRegistry $apps): void {
            $apps->register(StremioApp::CODE, StremioApp::class);
            $apps->register(StremioWebApp::CODE, StremioWebApp::class);
        });
    }
}
