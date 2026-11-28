<?php

namespace App\Integrations\WatchApps;

/**
 * An app the play button can open a film or a show in, through a link the
 * app itself answers to. Each says how far its links reach: one that cannot
 * open a season or an episode opens the show and says so.
 */
interface WatchApp
{
    /** The app's name as the button and the settings page show it. */
    public function name(): string;

    /** The link to the target in this app; null when the app cannot find the title by the ids we hold. */
    public function link(PlayTarget $target): ?PlayLink;
}
