<?php

namespace App\Notifications\Channels\Data;

/** A change of settings stopped a digest between successful requests. */
final readonly class InterruptedDigest
{
    /** @param  list<string>  $deliveredIds  inbox entries already sent to the service */
    public function __construct(public array $deliveredIds) {}
}
