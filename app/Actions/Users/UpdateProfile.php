<?php

namespace App\Actions\Users;

use App\Accounts\Data\AvatarChange;
use App\Models\User;
use App\Support\AvatarImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The profile form saved whole, in one write: a portrait that cannot be
 * stored leaves the other fields as they were. An upload is re-encoded, never
 * published as it came ({@see AvatarImage}); the file it replaces is deleted
 * once the account no longer points at it.
 */
final readonly class UpdateProfile
{
    /**
     * @param  array<string, mixed>  $profile  the account's own fields, validated
     * @param  AvatarChange|null  $avatar  null leaves the portrait as it is
     */
    public function execute(User $user, array $profile, ?AvatarChange $avatar): void
    {
        $previous = $user->avatar_path;
        $path = $avatar === null ? $previous : self::stored($avatar->upload);

        $user->fill($profile);
        $user->avatar_path = $path;

        try {
            $user->save();
        } catch (Throwable $e) {
            self::discard($path, keeping: $previous);

            throw $e;
        }

        self::discard($previous, keeping: $path);
    }

    private static function stored(?string $upload): ?string
    {
        if ($upload === null) {
            return null;
        }

        $path = 'avatars/'.Str::uuid().'.webp';
        Storage::disk('public')->put($path, AvatarImage::encode($upload));

        return $path;
    }

    private static function discard(?string $path, ?string $keeping): void
    {
        if ($path !== null && $path !== $keeping) {
            Storage::disk('public')->delete($path);
        }
    }
}
