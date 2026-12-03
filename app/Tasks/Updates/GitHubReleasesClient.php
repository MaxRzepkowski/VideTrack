<?php

namespace App\Tasks\Updates;

use App\Integrations\ServiceHttpClient;
use App\Support\HttpRetry;
use App\Support\Payload;
use App\Support\ServiceRejected;
use App\Support\ServiceUnavailable;

/**
 * Asks GitHub for a repository's newest release, with no credentials: a
 * request when About opens with nothing fresh remembered, a few a day, well
 * inside GitHub's limit for anonymous clients. A dropped connection or a
 * server error is asked again, an answered refusal (a limit) never is.
 */
final readonly class GitHubReleasesClient
{
    public const TRIES = 3;

    private const SERVICE = 'GitHub';

    private const BASE_URL = 'https://api.github.com';

    private const TIMEOUT_SECONDS = 10;

    private const FIRST_RETRY_MS = 1000;

    public function __construct(private ServiceHttpClient $http) {}

    /**
     * The tag of the newest published release of `owner/name`; null when the
     * repository has published none.
     *
     * @throws ServiceUnavailable GitHub could not be reached or kept failing
     * @throws ServiceRejected GitHub refused the request (its limit, most often)
     */
    public function latestTag(string $repository): ?string
    {
        $request = $this->http->request(self::BASE_URL, self::TIMEOUT_SECONDS)->withHeaders(['Accept' => 'application/vnd.github+json']);
        $response = $this->http->reach(self::SERVICE, ServiceUnavailable::class, fn () => $this->http
            ->retrying($request, self::TRIES, self::FIRST_RETRY_MS, HttpRetry::isTransient(...))
            ->get("/repos/{$repository}/releases/latest"));

        return match (true) {
            $response->successful() => Payload::string(Payload::map($response->json()), 'tag_name'),
            $response->notFound() => null,
            $response->serverError() => throw new ServiceUnavailable('import.service_answered_try_later', ['service' => self::SERVICE, 'status' => $response->status()]),
            default => throw new ServiceRejected('import.service_refused_the_request', ['service' => self::SERVICE, 'status' => $response->status()]),
        };
    }
}
