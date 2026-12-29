<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Which failed outbound requests are worth a second try.
 *
 * Laravel's retry() repeats EVERY failed status unless told otherwise, so a
 * wrong key turns one 401 into a burst of them — which is how an IP ends up
 * banned for a day. A server that has answered with a
 * 4xx has said what it means; only a dropped connection or a 5xx is transient.
 */
final class HttpRetry
{
    /**
     * @param  Throwable|null  $exception  null for an answer that is no failure to the client (an unfollowed redirect)
     */
    public static function isTransient(?Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        return $exception instanceof RequestException && $exception->response->serverError();
    }

    /**
     * What an answered failure means: the service failing on its side, or
     * asking to be waited out, is an outage that may pass on its own; any
     * other 4xx is a refusal that asking again will not change.
     */
    public static function isOutage(Response $response): bool
    {
        return $response->serverError() || $response->status() === 429;
    }

    /** A service may name a delay or an absolute HTTP date. */
    public static function retryAfter(Response $response, int $default): int
    {
        $header = trim($response->header('Retry-After'));

        if (ctype_digit($header)) {
            $seconds = filter_var(ltrim($header, '0'), FILTER_VALIDATE_INT);

            return is_int($seconds) && $seconds > 0 && $seconds <= PHP_INT_MAX - now()->getTimestamp() ? $seconds : $default;
        }

        $until = Payload::instant($header);
        if ($until === null || $until->toRfc7231String() !== $header) {
            return $default;
        }

        $seconds = $until->getTimestamp() - now()->getTimestamp();

        return $seconds > 0 ? $seconds : $default;
    }
}
