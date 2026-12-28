<?php

namespace App\Integrations\Discord;

/** The text of one Discord message and the inbox entries it covers. */
final readonly class DiscordDigestPart
{
    /** @param  list<string>  $notificationIds */
    public function __construct(public string $content, public array $notificationIds) {}
}
