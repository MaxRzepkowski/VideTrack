<?php

namespace App\Actions\Media;

use App\Catalog\MediaItemSummaries;
use App\Enums\PlayOutcome;
use App\Models\MediaItem;
use App\Models\Play;
use App\Models\User;
use App\Notifications\Events\TitlesRemoved;
use App\Notifications\MediaEventPayload;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/** One show's newly withdrawn episodes, grouped by the viewers who finished them. */
final readonly class AnnounceArchivedEpisodes
{
    use Localizable {
        withLocale as private;
    }

    public function __construct(
        private MediaItemSummaries $cards,
        private SendMediaNotification $send,
    ) {}

    /**
     * @param  list<int>  $withdrawn  new withdrawals from one provider listing
     * @return int notifications sent
     */
    public function execute(array $withdrawn): int
    {
        if ($withdrawn === []) {
            return 0;
        }

        $episodes = MediaItem::query()->whereKey($withdrawn)
            ->where('type', 'episode')->whereNotNull('gone_at')
            ->with('parent.parent')->get()->keyBy('id');
        if ($episodes->isEmpty()) {
            return 0;
        }

        $plays = Play::query()->whereIn('media_item_id', $episodes->modelKeys())
            ->where('outcome', PlayOutcome::Completed)->distinct()->orderBy('media_item_id')
            ->get(['user_id', 'media_item_id']);
        $watched = [];
        foreach ($plays as $play) {
            $watched[$play->user_id][] = $episodes[$play->media_item_id];
        }

        $sent = 0;
        $viewers = User::query()->whereKey(array_keys($watched))->with('notificationChannels')->get();
        foreach ($viewers as $user) {
            // The archive is already written. A broken channel must not
            // cost the other viewers their only notice of this change.
            try {
                $event = $this->withLocale($user->preferredLocale(), fn (): MediaEventPayload => TitlesRemoved::episodes($watched[$user->id], $this->cards));
                if ($event->wantedBy($user) && $this->send->execute($user, $event)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }
}
