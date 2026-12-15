<?php

namespace App\Support;

/**
 * An address that names the computer it is read on (`tracker.loopback_hosts`):
 * from anywhere else it leads nowhere — a webhook a media server in its own
 * container sends to it, a link in a notification opened on a phone.
 */
final class LoopbackAddress
{
    public static function is(string $url): bool
    {
        return in_array(self::host($url), config()->array('tracker.loopback_hosts'), true);
    }

    /**
     * An address a browser takes for itself, so a page from it is a secure
     * context over plain HTTP too. Narrower than is(): `app` and `0.0.0.0`
     * lead to this computer from the server, never from a browser.
     */
    public static function isBrowserLoopback(string $url): bool
    {
        $host = self::host($url);

        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || $host === '::1'
            || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.'));
    }

    private static function host(string $url): string
    {
        return trim(mb_strtolower((string) parse_url($url, PHP_URL_HOST)), '[]');
    }
}
