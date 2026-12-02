<?php

namespace App\Integrations\Import;

use App\Actions\Tracking\HideEvent;
use App\Actions\Users\BackfillPreference;
use App\Actions\Users\BackfillProfileField;
use App\Catalog\Events\EventStore;
use App\Integrations\Import\Rows\HiddenEventRow;
use App\Integrations\Import\Rows\PreferenceRow;
use App\Integrations\Import\Rows\ProfileRow;

/**
 * The rows a backup brings about the account rather than a title: each is
 * written through its action and counted when the account took it.
 */
final readonly class AccountRows
{
    public function __construct(
        private BackfillProfileField $profile,
        private BackfillPreference $preference,
        private HideEvent $hide,
        private EventStore $events,
    ) {}

    public function write(ImportRun $run, ProfileRow|PreferenceRow|HiddenEventRow $row): void
    {
        if ($row instanceof HiddenEventRow) {
            $this->hide($run, $row);

            return;
        }

        $run->restoredSetting(match (true) {
            $row instanceof ProfileRow => $this->profile->execute($run->user, $row->field, $row->value),
            $row instanceof PreferenceRow => $this->preference->execute($run->user, $row->key, $row->value),
        });
    }

    /**
     * An event this instance does not know yet stays visible, without a word:
     * the calendar holds only the events its provider still lists.
     */
    private function hide(ImportRun $run, HiddenEventRow $row): void
    {
        $event = $this->events->find($row->provider, $row->ref);

        if ($event !== null && $this->hide->execute($run->user, $event)) {
            $run->restoredHiddenEvent();
        }
    }
}
