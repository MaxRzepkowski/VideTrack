<?php

namespace App\Integrations\Stremio;

/**
 * Stremio in the browser: nothing to install, the title opens in a new tab.
 */
final class StremioWebApp extends StremioLinks
{
    public const CODE = 'stremio-web';

    public function name(): string
    {
        return 'Stremio Web';
    }

    protected function base(): string
    {
        return 'https://web.stremio.com/#/';
    }

    protected function opensBeside(): bool
    {
        return true;
    }
}
