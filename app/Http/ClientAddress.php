<?php

namespace App\Http;

use Illuminate\Http\Request;
use LogicException;

/**
 * Where a request comes from, as a rate limit counts it. An IPv4 address is
 * one client; an IPv6 /64 network is handed to one home or one machine whole,
 * so counting its addresses one by one would give a guesser billions of fresh
 * budgets. An IPv4 address written as IPv6 counts as itself.
 */
final class ClientAddress
{
    /** The bits of an IPv6 address that name the network handed out whole. */
    private const IPV6_NETWORK_BITS = 64;

    private const IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public static function bucket(Request $request): string
    {
        $address = (string) $request->ip();
        $packed = inet_pton($address);

        if ($packed === false || strlen($packed) === 4) {
            return $address;
        }

        if (str_starts_with($packed, self::IPV4_MAPPED_PREFIX)) {
            return inet_ntop(substr($packed, strlen(self::IPV4_MAPPED_PREFIX))) ?: throw new LogicException('Four bytes are an IPv4 address.');
        }

        $network = str_pad(substr($packed, 0, intdiv(self::IPV6_NETWORK_BITS, 8)), strlen($packed), "\0");

        return (inet_ntop($network) ?: throw new LogicException('Sixteen bytes are an IPv6 address.')).'/'.self::IPV6_NETWORK_BITS;
    }
}
