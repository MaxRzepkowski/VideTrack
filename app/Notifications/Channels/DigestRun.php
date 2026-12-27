<?php

namespace App\Notifications\Channels;

/** What one hourly digest run did, channel by channel, for its task summary. */
final class DigestRun
{
    public int $sent = 0;

    public int $failed = 0;

    public int $empty = 0;

    public int $done = 0;

    public int $waiting = 0;

    public function summary(): string
    {
        return __('tasks.summary_digests', [
            'sent' => $this->sent,
            'failed' => $this->failed,
            'empty' => $this->empty,
            'done' => $this->done,
            'waiting' => $this->waiting,
            'hour' => sprintf('%02d:00', DailyDigests::HOUR),
        ]);
    }
}
