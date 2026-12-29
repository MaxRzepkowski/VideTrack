<?php

namespace App\Listeners;

use App\Actions\Library\CaptureIssueReads;
use App\Events\Media\IssueOrderChanging;
use App\Models\MediaUserState;
use App\Models\Play;
use App\Support\Numbers;

/** An old counter refers to the previous order, even when a new number is inserted at the front. */
final readonly class PreserveIssueProgress
{
    public function __construct(private CaptureIssueReads $capture) {}

    public function handle(IssueOrderChanging $event): void
    {
        $readers = MediaUserState::query()->select('user_id')
            ->where('media_item_id', $event->series->id)->where('progress', '>', 0)
            ->union(Play::query()->select('user_id')->where('media_item_id', $event->series->id)
                ->whereNull('watch_cycle_id')->where('issues_mapped', false));

        $ids = Numbers::ints($readers->pluck('user_id'));
        $this->capture->execute($ids, $event->series, orderChange: $event);
        $event->includeReaders($ids);
    }
}
