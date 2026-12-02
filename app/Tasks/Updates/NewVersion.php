<?php

namespace App\Tasks\Updates;

use App\Support\ExternalServiceException;
use App\Support\Payload;
use App\Tasks\Data\TaskLine;
use App\Tasks\Maintenance\CheckReport;
use App\Tasks\Maintenance\Contracts\MaintenanceCheck;
use App\Tasks\Maintenance\Data\CheckLine;
use App\Tasks\Maintenance\MaintenanceWindow;

/**
 * The newest release of the instance's source, asked once a night. Its line
 * is what the Instance page and About read to say a newer version is out; no
 * answer is no news, never a problem to raise.
 */
final readonly class NewVersion implements MaintenanceCheck
{
    public const CODE = 'new-version';

    /** The line's subject: the newest release, its tag the line's `version`. */
    private const LATEST = 'latest';

    public function __construct(
        private SourceReleases $releases,
        private GitHubReleasesClient $github,
    ) {}

    public function label(): string
    {
        return __('tasks.new_version_check');
    }

    public function window(): MaintenanceWindow
    {
        return MaintenanceWindow::Nightly;
    }

    public function order(): int
    {
        return 50;
    }

    public function applies(): bool
    {
        return config()->boolean('tracker.check_for_updates') && $this->releases->repository() !== null;
    }

    /**
     * The tag of the newest release a run of this check found, as its lines were kept.
     *
     * @param  list<CheckLine>  $lines
     */
    public static function latestTag(array $lines): ?string
    {
        $latest = array_find($lines, fn (CheckLine $line): bool => $line->subject === self::LATEST);

        return $latest === null ? null : Payload::string($latest->state->params ?? [], 'version');
    }

    public function run(CheckReport $report): void
    {
        $repository = $this->releases->repository();

        if ($repository === null) {
            return;
        }

        // GitHub not answering is no news for the instance: the line says why, at no level that asks for the admin.
        try {
            $tag = $this->github->latestTag($repository);
            $state = $tag === null ? new TaskLine('tasks.no_release_published') : new TaskLine('tasks.version_tag', ['version' => $tag]);
        } catch (ExternalServiceException $e) {
            $state = new TaskLine($e->key(), $e->context());
        }

        $report->add(CheckLine::row(self::LATEST, 'tasks.newest_release', $state));
    }
}
