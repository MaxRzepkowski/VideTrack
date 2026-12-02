<?php

namespace App\Tasks\Updates;

use App\Models\MaintenanceCheckState;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Updates\Data\UpdateNotice;

/** The newer release the nightly check found, if there is one and the check still runs. */
final readonly class AvailableUpdate
{
    public function __construct(
        private NewVersion $check,
        private SourceReleases $releases,
    ) {}

    public function find(): ?UpdateNotice
    {
        $repository = $this->releases->repository();

        // Switched off since its last run: what it found then is not said.
        if ($repository === null || ! $this->check->applies()) {
            return null;
        }

        $state = MaintenanceCheckState::query()->where('code', NewVersion::CODE)->first();
        $tag = NewVersion::latestTag(CheckLine::listFromStored($state?->result));

        return $tag !== null && $this->releases->isNewer($tag) ? new UpdateNotice($this->releases->versionOf($tag), $this->releases->pageOf($repository, $tag)) : null;
    }
}
