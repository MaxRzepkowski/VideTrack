<?php

namespace App\Tasks\Attention;

use App\Tasks\Attention\Contracts\AttentionSource;
use App\Tasks\Attention\Data\AttentionItem;
use App\Tasks\Attention\Data\AttentionLink;
use App\Tasks\Attention\Data\PageVisit;
use App\Tasks\Maintenance\CheckLevel;
use App\Tasks\Updates\UpdateCheck;
use App\Tasks\Updates\UpdateState;

/**
 * A release newer than the one running, as About last found it: updating is
 * the admin's to do. A warning, so it waits on the overview and does not
 * raise the home page's banner; reading it asks GitHub nothing.
 */
final readonly class NewRelease implements AttentionSource
{
    public function __construct(private UpdateCheck $updates) {}

    public function items(PageVisit $visit): array
    {
        $status = $this->updates->known();

        if ($status->state !== UpdateState::Behind || $status->url === null) {
            return [];
        }

        return [new AttentionItem(
            CheckLevel::Warning,
            __('common.version_is_available', ['version' => $status->latest]),
            [],
            null,
            new AttentionLink(__('common.whats_new'), $status->url),
        )];
    }
}
