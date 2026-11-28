<?php

namespace App\Integrations\WatchApps;

use App\Accounts\Preferences\UserPreferences;
use App\Support\Payload;
use App\Support\ServiceRegistry;

/**
 * The apps the play button can open titles in; the user picks one or none.
 *
 * @extends ServiceRegistry<WatchApp>
 */
final class WatchAppRegistry extends ServiceRegistry
{
    /** The setting the chosen app's code is stored under; none chosen keeps the button off. */
    public const PREFERENCE = 'watch_app';

    /** The app this user plays titles in; null with the button off, or when their app is no longer offered. */
    public function chosenBy(UserPreferences $preferences): ?WatchApp
    {
        $code = Payload::string($preferences->toStored(), self::PREFERENCE);

        return $code === null ? null : $this->find($code);
    }

    /**
     * Each app's name by its code, in the order the settings page lists them.
     *
     * @return array<string, string>
     */
    public function names(): array
    {
        return array_combine($this->codes(), array_map(fn (WatchApp $app): string => $app->name(), $this->all()));
    }

    protected function kind(): string
    {
        return 'watch app';
    }
}
