<?php

use App\Support\LoopbackAddress;
use Tests\TestCase;

uses(TestCase::class);

test('an address naming the computer it is read on is a loopback one', function (string $url, bool $loopback) {
    expect(LoopbackAddress::is($url))->toBe($loopback);
})->with([
    'localhost' => ['http://localhost:8080', true],
    'the loopback address' => ['http://127.0.0.1/', true],
    'the IPv6 loopback, in brackets' => ['http://[::1]:8080', true],
    "the instance's own service name" => ['http://app:8080/webhooks/plex', true],
    'a network address' => ['http://192.168.1.20:8080', false],
    'a name' => ['https://tracker.example.com', false],
    'upper case' => ['http://LOCALHOST', true],
]);

test('a browser takes localhost and the loopback addresses for itself, nothing a server alone calls home', function (string $url, bool $loopback) {
    expect(LoopbackAddress::isBrowserLoopback($url))->toBe($loopback);
})->with([
    'localhost' => ['http://localhost:8080', true],
    'a name under localhost' => ['http://videtrack.localhost', true],
    'any loopback IPv4 address' => ['http://127.0.0.2/', true],
    'the IPv6 loopback, in brackets' => ['http://[::1]:8080', true],
    'upper case' => ['http://LOCALHOST', true],
    "the instance's own service name" => ['http://app:8080', false],
    'the address of every interface' => ['http://0.0.0.0:8080', false],
    'a name that only starts like localhost' => ['http://localhost.example.com', false],
    'a name that only starts like a loopback address' => ['http://127.example.com', false],
    'a network address' => ['http://192.168.1.20:8080', false],
]);
