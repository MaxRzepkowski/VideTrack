<?php

namespace App\Integrations\Stremio;

/**
 * The Stremio app installed on the device, through its stremio:// links.
 */
final class StremioApp extends StremioLinks
{
    public const CODE = 'stremio';

    public function name(): string
    {
        return 'Stremio';
    }

    protected function base(): string
    {
        return 'stremio:///';
    }

    protected function opensBeside(): bool
    {
        return false;
    }
}
