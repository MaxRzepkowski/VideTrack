<?php

namespace App\Accounts;

use App\Models\User;
use App\Support\Locales;
use Illuminate\Validation\Rule;

/**
 * A part of the profile a backup carries: what the account says about itself
 * and how it is shown. The name and the address stay with the account they
 * belong to, and the avatar is a file of its own.
 */
enum ProfileField: string
{
    case Bio = 'bio';
    case Locale = 'locale';
    case IsPrivate = 'is_private';

    public const BIO_MAX = 500;

    /**
     * What the field takes, wherever it comes from (the profile form, a
     * restored backup).
     *
     * @return list<mixed>
     */
    public function rules(): array
    {
        return match ($this) {
            self::Bio => ['nullable', 'string', 'max:'.self::BIO_MAX],
            self::Locale => ['string', Rule::in(Locales::supported())],
            self::IsPrivate => ['boolean'],
        };
    }

    /** What the account holds; none while it keeps what every account starts with. */
    public function of(User $user): string|bool|null
    {
        $value = match ($this) {
            self::Bio => $user->bio,
            self::Locale => $user->locale,
            self::IsPrivate => $user->is_private,
        };

        return self::isStart($value) ? null : $value;
    }

    /** Whether a value is what every account starts with: no bio, no language of its own, a public profile. */
    public static function isStart(string|bool|null $value): bool
    {
        return $value === null || $value === '' || $value === false;
    }
}
