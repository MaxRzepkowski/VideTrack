<?php

namespace App\Actions\Users;

use App\Accounts\Preferences\PreferenceDefaults;
use App\Accounts\Preferences\UserPreferences;
use App\Models\User;
use App\Support\Payload;
use Illuminate\Support\Facades\DB;

/**
 * A setting brought from elsewhere (a backup) onto an account that has not
 * chosen it: what the account changed stays, as history from an import never
 * overwrites what the library holds. A setting made of parts (the own sources
 * of each kind of title, a level per provider) is filled part by part.
 */
final readonly class BackfillPreference
{
    public function __construct(private UpdatePreferences $update) {}

    /**
     * Answers whether the setting changed.
     *
     * @param  mixed  $value  held to the settings' rules, in its stored form
     */
    public function execute(User $user, string $key, mixed $value): bool
    {
        // Read again inside the write: the user may change a setting while their import runs.
        return DB::transaction(function () use ($user, $key, $value): bool {
            $change = $this->change(User::query()->findOrFail($user->id)->preferences, $key, $value);

            if ($change === null) {
                return false;
            }

            $this->update->execute($user, $change);

            return true;
        });
    }

    /**
     * @return array<string, mixed>|null none when the account keeps what it has
     */
    private function change(UserPreferences $preferences, string $key, mixed $value): ?array
    {
        if (array_key_exists($key, PreferenceDefaults::ALL)) {
            $fills = $preferences->followsDefault($key) && ! $preferences->merge([$key => $value])->followsDefault($key);

            return $fills ? [$key => $value] : null;
        }

        $own = Payload::named($preferences->toStored()[$key] ?? null);
        $filled = [...Payload::named($value), ...$own];

        return count($filled) > count($own) ? [$key => $filled] : null;
    }
}
