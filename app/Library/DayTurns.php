<?php

namespace App\Library;

use App\Accounts\UserCalendar;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * An account's day has turned: an episode out on the new one joins its counts
 * and may be the one up next, a change no write announces. Midnight comes at
 * another hour in every zone, so each account is looked at once for each of
 * its own days, whenever that is noticed; what was looked at lives in the
 * cache, and an account looked at twice only costs the work.
 */
final readonly class DayTurns
{
    /** How far back a release is still picked up: a scheduler asleep for a few days still catches up. */
    public const LOOKBACK_DAYS = 7;

    public function __construct(private LibraryProjector $projector) {}

    /**
     * Works out again the titles with an episode out in the last days, for
     * every account whose day has turned since it was last looked at.
     *
     * @return array<int, list<int>> user id => the titles worked out for them
     */
    public function project(): array
    {
        $users = User::query()->get()->keyBy(fn (User $user): string => "library-day:{$user->id}");
        // Each day told once, before the work: one that turns meanwhile is still to be looked at.
        $days = $users->map(fn (User $user): string => $this->day($user))->all();
        $seen = Cache::many(array_keys($days));
        $turned = $users->filter(fn (User $user, string $key): bool => ($seen[$key] ?? null) !== $days[$key]);

        if ($turned->isEmpty()) {
            return [];
        }

        $projected = $this->projector->projectReleasedSince(today()->subDays(self::LOOKBACK_DAYS), $turned->values());

        Cache::putMany(array_intersect_key($days, $turned->all()), now()->addDays(self::LOOKBACK_DAYS));

        return $projected;
    }

    /** The account's day by its first moment: another zone is another day, though the date reads the same. */
    private function day(User $user): string
    {
        return UserCalendar::of($user)->today()->toIso8601String();
    }
}
