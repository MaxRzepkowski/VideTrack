<?php

namespace App\Accounts;

use Illuminate\Support\Str;

/**
 * The one form an account's e-mail address takes: lower case, so whichever
 * way someone types it (at sign-in, in a reset request, in ADMIN_EMAIL, or as
 * a provider sends it) it names the same account, and two accounts never
 * differ by case alone.
 */
final class AccountEmail
{
    public static function normalize(string $typed): string
    {
        return Str::lower(trim($typed));
    }
}
