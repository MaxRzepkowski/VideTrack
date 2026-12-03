<?php

namespace App\Tasks\Updates;

use App\Support\ExternalServiceException;
use App\Support\Payload;
use App\Tasks\Updates\Data\VersionStatus;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a release newer than the running version is out. GitHub is asked
 * only when a page that shows the version is opened and nothing fresh is
 * remembered, so an instance nobody looks at asks nothing; the answer is kept
 * for hours, a failure for one, since GitHub's refusal is mostly its hourly
 * limit for anonymous clients.
 */
final readonly class UpdateCheck
{
    private const CACHE_KEY = 'updates.newest-release';

    public const ANSWER_KEPT_HOURS = 12;

    public const FAILURE_KEPT_HOURS = 1;

    public function __construct(
        private SourceReleases $releases,
        private GitHubReleasesClient $github,
    ) {}

    /** What the last answer said, without asking: unchecked when none is remembered. */
    public function known(): VersionStatus
    {
        $version = config()->string('tracker.version');
        $repository = $this->repository();

        if ($repository === null) {
            return new VersionStatus($version, UpdateState::Off);
        }

        if (! $this->releases->runsRelease()) {
            return new VersionStatus($version, UpdateState::FromSource);
        }

        $remembered = Payload::map(Cache::get(self::CACHE_KEY));
        $checkedAt = Payload::string($remembered, 'checkedAt');

        if ($checkedAt === null) {
            return new VersionStatus($version, UpdateState::Unchecked);
        }

        if (Payload::bool($remembered, 'answered') !== true) {
            return new VersionStatus($version, UpdateState::Unanswered, checkedAt: $checkedAt);
        }

        $tag = Payload::string($remembered, 'tag');
        $latest = $tag === null ? null : $this->releases->versionOf($tag);

        return $tag !== null && $this->releases->isNewer($tag)
            ? new VersionStatus($version, UpdateState::Behind, $latest, $this->releases->pageOf($repository, $tag), $checkedAt)
            : new VersionStatus($version, UpdateState::UpToDate, $latest, checkedAt: $checkedAt);
    }

    /** Asks GitHub when nothing fresh is remembered, and remembers what it answered. */
    public function check(): VersionStatus
    {
        $repository = $this->repository();

        if ($repository === null || $this->known()->state !== UpdateState::Unchecked) {
            return $this->known();
        }

        try {
            $remembered = ['answered' => true, 'tag' => $this->github->latestTag($repository)];
            $keptHours = self::ANSWER_KEPT_HOURS;
        } catch (ExternalServiceException) {
            $remembered = ['answered' => false];
            $keptHours = self::FAILURE_KEPT_HOURS;
        }

        Cache::put(self::CACHE_KEY, [...$remembered, 'checkedAt' => now()->toIso8601String()], now()->addHours($keptHours));

        return $this->known();
    }

    /** The repository to ask; null when the operator switched the check off or the source is not on GitHub. */
    private function repository(): ?string
    {
        return config()->boolean('tracker.check_for_updates') ? $this->releases->repository() : null;
    }
}
