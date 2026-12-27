<?php

namespace App\Catalog\Providers\Concerns;

use App\Catalog\ProviderBusy;
use App\Catalog\ProviderCredential;
use App\Catalog\ProviderException;
use App\Catalog\ProviderKeyRejected;
use App\Catalog\ProviderRejected;
use App\Support\ConnectionFailure;
use App\Support\HttpRetry;
use App\Support\Payload;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Outbound-request plumbing shared by the provider HTTP clients: one place for
 * the timeout/retry/JSON policy and for turning a dropped connection into a
 * uniform ProviderException. Each client still owns its own auth, request shape
 * and response-body handling — only the transport boilerplate lives here.
 */
trait SendsHttpRequests
{
    private const HTTP_TIMEOUT_SECONDS = 15;

    private const HTTP_RETRIES = 2;

    private const HTTP_RETRY_DELAY_MS = 250;

    /** How much of a service's own word for a failure the admin is shown. */
    public const REASON_LENGTH = 80;

    /**
     * A pending request pre-configured with the shared timeout, retry and
     * Accept policy and the instance's User-Agent; pass a base URL to bind the
     * client's host. Only transient failures are retried — never an answered
     * 4xx. A client on a render path may ask for a shorter timeout and no
     * retries. The User-Agent is set here because some services turn away
     * the HTTP library's default name.
     */
    protected function httpClient(
        ?string $baseUrl = null,
        int $timeoutSeconds = self::HTTP_TIMEOUT_SECONDS,
        int $retries = self::HTTP_RETRIES,
    ): PendingRequest {
        $client = Http::timeout($timeoutSeconds)
            ->retry($retries, self::HTTP_RETRY_DELAY_MS, HttpRetry::isTransient(...), throw: false)
            ->acceptJson()
            ->withUserAgent(config()->string('tracker.http.user_agent'));

        return $baseUrl === null ? $client : $client->baseUrl($baseUrl);
    }

    /** A credential the service cannot be asked without ({@see ProviderCredential}). */
    protected function credential(string $configKey, string $envName): string
    {
        return ProviderCredential::read($configKey, $envName);
    }

    /**
     * What a failed answer means: the key refused (a 401), the request
     * refused (another 4xx; a 403 is a scope or an operation the key may not
     * ask for, not the key), busy (a 429, waited out for as long as
     * `Retry-After` says), or not available this time (a 5xx). "Not found"
     * (404) is each client's own case, read before this. The status and the
     * service's own word for it ride along, for the admin's view of its health.
     */
    protected function failure(Response $response, string $service, string $path): ProviderException|ProviderRejected
    {
        $said = ['service' => $service, 'path' => $path, ...self::answerOf($response)];

        if ($response->status() === 429) {
            return new ProviderBusy('import.service_asked_to_wait', HttpRetry::retryAfter($response, ProviderBusy::DEFAULT_RETRY_AFTER_SECONDS), $said);
        }

        if (HttpRetry::isOutage($response) || ! $response->clientError()) {
            return new ProviderException('import.service_answered_try_later', $said);
        }

        return $response->status() === 401
            ? new ProviderKeyRejected('tasks.provider_refuses_the_key', ['provider' => $service, ...$said])
            : new ProviderRejected('import.service_answered_to', $said);
    }

    /**
     * The status of a failed answer and the word the service gave for it
     * (`invalid_token`), cut short: it is shown to the admin as it came.
     *
     * @return array{status: int, reason?: string}
     */
    protected static function answerOf(Response $response): array
    {
        $body = Payload::map($response->json());
        $reason = Payload::string($body, 'error') ?? Payload::string($body, 'status_message') ?? Payload::string($body, 'message');

        return $reason === null
            ? ['status' => $response->status()]
            : ['status' => $response->status(), 'reason' => Str::limit($reason, self::REASON_LENGTH)];
    }

    /**
     * Run $call and translate a dropped connection (all retries exhausted) into
     * a ProviderException naming the service. The cURL exception is not
     * chained: its message carries the request URI with any key in the query,
     * and a chained cause ends up in failed_jobs and in report() output.
     *
     * @param  Closure(): Response  $call
     */
    protected function guardConnection(string $service, Closure $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException $e) {
            $reason = ConnectionFailure::reason($e);

            throw $reason === null
                ? new ProviderException('tasks.provider_is_not_answering', ['provider' => $service])
                : new ProviderException('import.service_unreachable', ['service' => $service, 'reason' => $reason]);
        }
    }
}
