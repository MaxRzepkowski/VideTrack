<?php

namespace App\Support\Delivery;

/** The log and array mailers keep messages on this instance. */
final class OutgoingMail
{
    private const LOCAL_ONLY = ['log', 'array'];

    public static function enabled(): bool
    {
        return ! in_array(config('mail.default'), self::LOCAL_ONLY, true);
    }
}
