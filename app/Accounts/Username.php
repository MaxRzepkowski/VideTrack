<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * What a username may look like — the one rule behind sign-up and the
 * profile form, and the free name an account made without the form (the
 * admin bootstrap, a first sign-in through an identity provider) is given.
 * It names the profile's address, so it stays lower-case letters, digits and
 * underscores; holding no "@", it also tells a username typed at sign-in from
 * an e-mail.
 */
final class Username
{
    public const MIN = 3;

    public const MAX = 30;

    /** Characters a made-up name leaves free for a numbered suffix ("_12"). */
    public const SUFFIX_ROOM = 4;

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['string', 'min:'.self::MIN, 'max:'.self::MAX, 'regex:/^[a-z0-9_]+$/'];
    }

    /**
     * What names the account $typed stands for: its e-mail when it holds an
     * "@", which no username does, otherwise its username; both kept in
     * lower case. A `where` for the users table, or credentials for a sign-in.
     *
     * @return array{email: string}|array{username: string}
     */
    public static function lookup(string $typed): array
    {
        return str_contains($typed, '@') ? ['email' => AccountEmail::normalize($typed)] : ['username' => Str::lower($typed)];
    }

    /**
     * The first name nobody has yet, made from $wanted (an e-mail's local
     * part, a handle elsewhere) and numbered when taken; from $fallback when
     * too little of $wanted fits the rule.
     */
    public static function firstFree(string $wanted, string $fallback): string
    {
        $base = self::from($wanted) ?? $fallback;
        $candidate = $base;
        $suffix = 1;

        while (User::query()->where('username', $candidate)->exists()) {
            $candidate = $base.'_'.(++$suffix);
        }

        return $candidate;
    }

    /**
     * $wanted within the rule, with room left for a numbered suffix; null
     * when fewer than the minimum characters survive.
     */
    public static function from(string $wanted): ?string
    {
        $slug = str($wanted)->slug('_')->limit(self::MAX - self::SUFFIX_ROOM, '')->toString();

        return strlen($slug) < self::MIN ? null : $slug;
    }
}
