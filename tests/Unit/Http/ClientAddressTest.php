<?php

use App\Http\ClientAddress;
use Illuminate\Http\Request;

function bucketOf(string $address): string
{
    return ClientAddress::bucket(Request::create('/', server: ['REMOTE_ADDR' => $address]));
}

test('an IPv4 address is its own bucket', function () {
    expect(bucketOf('203.0.113.7'))->toBe('203.0.113.7')
        ->and(bucketOf('203.0.113.8'))->not->toBe(bucketOf('203.0.113.7'));
});

test('every address of one IPv6 /64 network shares a bucket', function () {
    expect(bucketOf('2001:db8:1:2::1'))->toBe(bucketOf('2001:db8:1:2:ffff:ffff:ffff:fffe'))
        ->and(bucketOf('2001:db8:1:2:abcd::9'))->toBe(bucketOf('2001:0db8:0001:0002:0000:0000:0000:0001'));
});

test('another IPv6 /64 network is another bucket', function () {
    expect(bucketOf('2001:db8:1:3::1'))->not->toBe(bucketOf('2001:db8:1:2::1'));
});

test('an IPv4 address written as IPv6 is the IPv4 address', function () {
    expect(bucketOf('::ffff:1.2.3.4'))->toBe('1.2.3.4');
});

test('an IPv6 bucket names its network', function () {
    expect(bucketOf('2001:db8:1:2::1'))->toBe('2001:db8:1:2::/64');
});

test('a request with no address has an empty bucket', function () {
    expect(ClientAddress::bucket(Request::create('/', server: ['REMOTE_ADDR' => null])))->toBe('');
});
