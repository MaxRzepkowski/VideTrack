<?php

namespace App\Accounts;

use App\Support\Payload;
use Illuminate\Contracts\Session\Session;

/**
 * "It was them, a moment ago": a confirmation (ConfirmsAccount) given before
 * a step that leaves the page and finishes later, such as the trip to an
 * identity provider. A session left open is not enough for that step, and
 * one confirmation lets through one step, the one it was given for, while it
 * is fresh.
 */
final readonly class FreshConfirmation
{
    /** Long enough to sign in at a provider, short enough not to outlive the moment. */
    public const LIFETIME_MINUTES = 10;

    private const KEY = 'account.confirmed';

    public function __construct(private Session $session) {}

    /** @param  string  $step  what the confirmation lets through, e.g. the provider to connect */
    public function record(string $step): void
    {
        $this->session->put(self::KEY, ['step' => $step, 'at' => now()->getTimestamp()]);
    }

    /** Whether a fresh confirmation for $step was there; any return from the step uses it up. */
    public function take(string $step): bool
    {
        $confirmed = Payload::named($this->session->pull(self::KEY));
        $at = Payload::int($confirmed, 'at');

        return Payload::string($confirmed, 'step') === $step
            && $at !== null
            && now()->getTimestamp() - $at <= self::LIFETIME_MINUTES * 60;
    }
}
