<?php

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

$app->booted(function () {
    Date::setTestNow('2026-10-10 12:00:00');
    Http::globalRequestMiddleware(function (RequestInterface $request) {
        $url = $request->getUri();
        if ($url->getAuthority() !== '127.0.0.1:9091') {
            file_put_contents('/tmp/unexpected-request', $url->getHost()."\n", FILE_APPEND);
            throw new LogicException('Unexpected provider request');
        }

        return $request;
    });
});
