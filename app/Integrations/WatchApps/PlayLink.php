<?php

namespace App\Integrations\WatchApps;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where the play button leads: the link, the app it opens, whether the app
 * lands on the whole show rather than the season or episode on screen, and
 * whether it opens beside VideTrack (a web app) rather than in its place.
 */
#[TypeScript]
final readonly class PlayLink
{
    public function __construct(
        public string $url,
        public string $app,
        public bool $wholeShow = false,
        public bool $opensBeside = false,
    ) {}
}
