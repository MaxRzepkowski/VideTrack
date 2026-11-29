<?php

namespace App\Integrations\Nuvio;

/**
 * One of a profile's change feeds, by the name its RPCs share: what Nuvio
 * counts as watched, and how far each playback got.
 */
enum NuvioFeed: string
{
    case History = 'watched_items';
    case Progress = 'watch_progress';

    public function cursorFunction(): string
    {
        return "sync_get_{$this->value}_delta_cursor";
    }

    public function changesFunction(): string
    {
        return "sync_pull_{$this->value}_delta";
    }
}
