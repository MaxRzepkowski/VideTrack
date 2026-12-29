<?php

namespace App\Actions\Media;

use App\Models\User;
use App\Notifications\Events\TitlesRemoved;
use App\Tasks\CatalogRefresh\CatalogRemovals;
use Illuminate\Support\Facades\DB;

/**
 * One notification per user for every title of theirs that became an archive
 * entry — gone from its provider, kept for their history — listing them all.
 */
final readonly class AnnounceArchivedTitles
{
    public function __construct(private SendMediaNotification $send) {}

    /** @param  array<int, list<int>>  $carried */
    public function execute(CatalogRemovals $removals, array $carried): int
    {
        $archived = $removals->pending($carried);
        $sent = $removals->sentCount();

        foreach (User::query()->whereIn('id', array_keys($archived))->get() as $user) {
            $event = TitlesRemoved::of($archived[$user->id]);

            if ($event->wantedBy($user)) {
                $sent += DB::transaction(function () use ($user, $event, $removals): int {
                    if (! $this->send->execute($user, $event)) {
                        return 0;
                    }

                    $removals->notified($user->id);

                    return 1;
                });
            }
        }

        return $sent;
    }
}
