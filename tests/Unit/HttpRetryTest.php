<?php

use App\Support\HttpRetry;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

function failedWith(int $status): RequestException
{
    return new RequestException(new Response(new Psr7Response($status)));
}

test('only a dropped connection or a server error is tried again', function (?Throwable $failure, bool $transient) {
    expect(HttpRetry::isTransient($failure))->toBe($transient);
})->with([
    'connection dropped' => [new ConnectionException('reset'), true],
    'server error' => [failedWith(503), true],
    'too many' => [failedWith(429), false],
    'refused' => [failedWith(401), false],
    // An unfollowed redirect reaches the check with no exception.
    'no failure' => [null, false],
]);

test('delay seconds allow leading zeroes and reject invalid numbers', function (string $header, int $seconds) {
    $response = new Response(new Psr7Response(429, ['Retry-After' => $header]));

    expect(HttpRetry::retryAfter($response, 15))->toBe($seconds);
})->with([
    ['03600', 3600],
    ['0', 15],
    ['-1', 15],
    ['9999999999999999999999', 15],
]);
