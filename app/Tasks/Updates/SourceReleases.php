<?php

namespace App\Tasks\Updates;

/**
 * Where this instance's releases are published: the repository its source
 * address names, when that is one on GitHub (a fork there asks for its own),
 * and whether a release is newer than the version running.
 */
final readonly class SourceReleases
{
    public function __construct(
        private string $sourceUrl,
        private string $runningVersion,
    ) {}

    /** `owner/name` of the source repository on GitHub; null for source kept anywhere else. */
    public function repository(): ?string
    {
        $matched = preg_match('#^https://github\.com/([\w.-]+/[\w.-]+?)(?:\.git)?/?$#', $this->sourceUrl, $parts);

        return $matched === 1 ? $parts[1] : null;
    }

    /** The page of the release a tag names. */
    public function pageOf(string $repository, string $tag): string
    {
        return "https://github.com/{$repository}/releases/tag/".rawurlencode($tag);
    }

    /** Whether `$tag` ("v0.7.0") is newer than the running version; a build from source ("dev") is never behind. */
    public function isNewer(string $tag): bool
    {
        $running = self::number($this->runningVersion);
        $latest = self::number($tag);

        return $running !== null && $latest !== null && version_compare($latest, $running, '>');
    }

    /** Whether the running version is a release, which a newer one can follow; a build from source is not. */
    public function runsRelease(): bool
    {
        return self::number($this->runningVersion) !== null;
    }

    /** The version a tag names, as the instance writes its own ("0.7.0" for "v0.7.0"). */
    public function versionOf(string $tag): string
    {
        return self::number($tag) ?? $tag;
    }

    /** "0.7.0" from "v0.7.0"; null for what is not a version number. */
    private static function number(string $version): ?string
    {
        $number = ltrim($version, 'vV');

        return preg_match('/^\d+(\.\d+)*$/', $number) === 1 ? $number : null;
    }
}
